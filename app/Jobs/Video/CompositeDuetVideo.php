<?php

namespace App\Jobs\Video;

use App\Models\Video;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use ProtoneMedia\LaravelFFMpeg\Exceptions\MediaException;
use ProtoneMedia\LaravelFFMpeg\ExportOutput;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

class CompositeDuetVideo implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 600;

    public $tries = 3;

    protected Video $video;

    /**
     * Create a new job instance.
     */
    public function __construct(Video $video)
    {
        $this->video = $video;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $disk = 's3';

        try {
            $this->video->refresh();

            $originalLoopId = $this->video->original_duet_id;
            $originalLoop = Video::published()->where('can_duet', true)->find($originalLoopId);

            if (! $originalLoop || ! $originalLoop->vid_optimized) {
                throw new \Exception('Missing original or upload paths for duet.');
            }

            $ogVideoPath = $this->video->vid;
            $composedVideoPath = str_replace('.mp4', '_duet.1080p.mp4', $this->video->vid);
            $layout = $this->video->duet_layout == 1 ? 'side-by-side' : 'vertical';

            $res = $this->compositeVideosToS3(
                $disk,
                $originalLoop->vid_optimized,
                $this->video->vid,
                $composedVideoPath,
                $layout
            );
        } catch (MediaException $e) {
            Log::error("Duet composition failed (FFmpeg) for duet ID: {$this->video->id}", [
                'error' => $e->getMessage(),
                'phase' => $e->phase,
                'category' => $e->category,
                'output' => $e->diagnostics,
            ]);

            throw $e;
        } catch (\Throwable $e) {
            Log::error("Duet composition failed for duet ID: {$this->video->id}", [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        } finally {
            try {
                if (isset($composedVideoPath) && ! empty($composedVideoPath)) {
                    $this->video->update([
                        'vid_optimized' => $composedVideoPath,
                        'duration' => $res['duration'] ?? 0,
                        'has_processed' => true,
                        'status' => 2,
                    ]);
                }
            } catch (\Throwable $updateException) {
                Log::warning('Failed to update duet video after composition', [
                    'error' => $updateException->getMessage(),
                ]);
            }
        }
    }

    /**
     * Composite two videos directly from S3 into a new S3 object using laravel-ffmpeg.
     */
    protected function compositeVideosToS3(
        string $disk,
        string $originalVideoPath,
        string $responseVideoPath,
        string $outputPath,
        string $layout
    ) {
        $original = FFMpeg::disk($disk)->open($originalVideoPath);
        $response = FFMpeg::disk($disk)->open($responseVideoPath);
        $originalMetadata = $original->probe();

        $exporter = $original->export();
        $second = $exporter->addInput($response);

        if ($layout === 'side-by-side') {
            $video1 = $originalMetadata->video();
            $video2 = $response->probe()->video();

            $width1 = $video1->width();
            $height1 = $video1->height();
            $width2 = $video2->width();
            $height2 = $video2->height();

            $scaledHeight1 = (int) round(360 * ($height1 / $width1) / 2) * 2;
            $scaledHeight2 = (int) round(360 * ($height2 / $width2) / 2) * 2;

            $maxHeight = max($scaledHeight1, $scaledHeight2);

            $exporter
                ->filterComplex("[0:v]scale=360:-2,setsar=1,pad=360:{$maxHeight}:(ow-iw)/2:(oh-ih)/2[left]")
                ->filterComplex("[{$second}:v]scale=360:-2,setsar=1,pad=360:{$maxHeight}:(ow-iw)/2:(oh-ih)/2[right]")
                ->filterComplex('[left][right]hstack=inputs=2[v]');
        } else {
            $targetWidth = 1080;
            $halfHeight = 960;

            $exporter
                ->filterComplex(
                    "[0:v]scale=-2:{$halfHeight}:force_original_aspect_ratio=decrease,".
                    "pad={$targetWidth}:{$halfHeight}:(ow-iw)/2:(oh-ih)/2:color=black,".
                    'setsar=1[top]'
                )
                ->filterComplex(
                    "[{$second}:v]scale=-2:{$halfHeight}:force_original_aspect_ratio=decrease,".
                    "pad={$targetWidth}:{$halfHeight}:(ow-iw)/2:(oh-ih)/2:color=black,".
                    'setsar=1[bottom]'
                )
                ->filterComplex('[top][bottom]vstack=inputs=2[v]');
        }

        $exporter
            ->filterComplex('[0:a]volume=0.5[a0]')
            ->filterComplex("[{$second}:a]volume=1.0[a1]")
            ->filterComplex('[a0][a1]amix=inputs=2:duration=shortest[a]')
            ->output($outputPath, fn (ExportOutput $output) => $output
                ->map('[v]')
                ->map('[a]')
                // FFmpeg's defaults, which version 8 relied on: metadata and chapters from the first input.
                ->metadataFrom(0)
                ->chaptersFrom(0)
                // Same rate control as version 8, whose X264 format passed both -b:v 1000k and -crf 23:
                // libx264 encoded with CRF 23 (single pass) and ignored the bitrate.
                ->video('libx264', crf: 23, preset: 'slow')
                ->audio('aac', bitrate: '128k')
                ->outputOptions(['-pix_fmt', 'yuv420p', '-movflags', '+faststart', '-ac', '2'])
                ->toDisk($disk)
                ->visibility('public'))
            ->save();

        // Version 8 reported the duration of the first input (the original loop).
        return ['duration' => (int) round($originalMetadata->duration() ?? 0)];
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error("Duet composition job failed permanently for duet ID: {$this->video->id}", [
            'error' => $exception->getMessage(),
        ]);
    }
}

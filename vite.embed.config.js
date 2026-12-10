import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

export default defineConfig({
    plugins: [vue()],
    build: {
        outDir: 'public',
        emptyOutDir: false,
        lib: {
            entry: 'resources/js/loops-embed.js',
            name: 'LoopsEmbed',
            formats: ['iife'],
            fileName: () => 'embed.js'
        },
        rolldownOptions: {
            output: {
                assetFileNames: 'embed.[ext]'
            }
        }
    }
})

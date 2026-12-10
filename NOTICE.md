# Notice of Modification

GritTime is a modified version of [Loops Server](https://github.com/joinloops/loops-server), by Daniel Supernault and the Loops contributors. It is licensed, like the original, under the [GNU Affero General Public License v3.0](LICENSE). This notice is given under section 5(a) of that license.

- **Original work:** Loops Server, https://github.com/joinloops/loops-server
- **Modified version:** GritTime, https://github.com/hustlebiginc/loops-server
- **Modified by:** hustlebiginc, starting 2026-12-09

## What was changed

- **Name:** the site is called GritTime in its interface and translations. The "Powered by Loops" credit and references to the wider Loops network are unchanged.
- **Dependencies:** updated the stack, including security fixes, PHP 8.4, Pest 5 and PHPUnit 13, Vite 8, and laravel-ffmpeg 9.
- **Video player:** replaced video.js with the browser's native video element, and kept the feed moving after a video fails to load.
- **Feed:** fixed the home and For You pages crashing after login.
- **Storage:** added the `MEDIA_STORAGE` setting for keeping media on local disk instead of S3-compatible storage.
- **Local development:** the `composer dev` queue worker now processes every queue.

For the full list of changes, compare this repository's history with the original:
https://github.com/hustlebiginc/loops-server/compare/joinloops:loops-server:main...hustlebiginc:loops-server:main

## Source code

Under section 13 of the AGPL, anyone who uses GritTime over a network can get its complete source code, including these changes, at https://github.com/hustlebiginc/loops-server.

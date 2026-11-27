=== Converter Studio – AVIF, WebP & HEIC Converter ===
Contributors: converterstudio
Tags: heic, avif, webp, image converter, image compression
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

HEIC to JPEG, AVIF/WebP copies, Office to PDF: made in your own browser or our free desktop app. No cloud to pay for, no credits, no host CPU needed.

== Description ==

[Converter Studio](https://converter.studio) converts the files WordPress and web browsers struggle with. iPhone photos (HEIC) become JPEGs, new ones before they upload. Every image gets AVIF or WebP copies. Videos get a poster image. Word, Excel and PowerPoint files get a PDF version with the free desktop app. A health scan lists what still causes trouble.

The conversion can run in your own browser (Chrome, Edge, Firefox or Safari), with encoders that ship inside the plugin: there is no cloud service to pay for, no credits, no limit on how many images you convert, and your web host's processor does not do the work. If you prefer, the free Converter Studio desktop app for Windows, macOS and Linux does it on your computer, opened from the plugin with one click: also without credits or a limit on how many files, for files up to 500 MB each (plus two files up to 1 GB and one up to 2 GB each month). Your web server can convert images too, with its own image library; the default, Automatic, lets it do what it can and the browser the rest.

The plugin needs no account or API key, has no quota, and sends nothing to converter.studio or any other service. Your files go only between your site (where it keeps its media) and your browser or computer. (The desktop app checks its large-file allowance with converter.studio; see External services below for exactly what it sends.)

**HEIC photos to JPEG**

iPhone photos (HEIC) do not show in most browsers. Converter Studio turns the ones in your library into JPEGs and keeps each HEIC file next to its JPEG. Photos WordPress already converted itself are recognised and left alone. New HEIC photos are converted before they upload.

**AVIF or WebP for your whole Media Library**

* Converts the full size and every sub-size of each image, for the images already in your library and for new uploads, even on hosts whose image library cannot make AVIF.
* Stores the copies next to the originals (photo-300x200.jpg gets photo-300x200.jpg.avif). Making copies never changes or deletes an original.
* Serves the copies with a `<picture>` element, with the original as the fallback for browsers that cannot show them. The markup is the same for every visitor, so page caches keep working.
* Skips a copy when it would be larger than the original.
* Reports how much you saved, and removes every copy with one click.

**Poster images for videos**

Videos uploaded without a poster get one: the frame at about one second becomes the video's featured image, which the video block takes as its poster when you add the video to a post.

**Office documents to PDF**

With the free desktop app, Word, Excel, PowerPoint, OpenDocument and RTF files in your library get a PDF version, added to the Media Library next to the document. Browsers and web servers cannot do this, so this one needs the app.

**Media health scan**

Lists HEIC photos, oversized images, big GIFs, images without AVIF or WebP copies, images not compressed yet, videos without a poster and Office documents without a PDF, each with a one-click fix, and the iPhone videos (MOV, HEVC) that Chrome and Firefox cannot play. The scan changes nothing and sends nothing anywhere: it reads your database (and a file's size where WordPress did not record it), and each user sees only the files they may edit.

**Optional: compressed versions of your JPEG and PNG files**

When you say yes on the plugin's welcome screen (or in Settings), every JPEG and PNG image, with every size WordPress made of it, gets a compressed version that visitors get instead of the original. Your original files are never changed.

* JPEGs are encoded again with MozJPEG at the quality you set (Smaller, Balanced or Higher); JPEGs already at or below that quality are left as they are, so nothing is compressed twice.
* PNGs are made smaller without any loss with OxiPNG.
* A version is kept only when it is at least 5% smaller than the original.
* The versions are new files in `wp-content/uploads/converter-studio/compressed/`, at the same paths as the originals. They are served in the images of your posts (also older posts that have the original's address), featured images, galleries and other images WordPress makes the markup for. The original stays at its own address: a direct link to it, a feed or another plugin that uses that address gets the original.
* Camera data (EXIF and XMP: GPS location, camera, dates) is left out of the compressed versions by default, and the colour profile is kept; you can keep the camera data instead. The original files keep theirs, as WordPress keeps it in the files you upload.
* One image (from its details in the Media Library) or the whole library (from the Overview) can use its originals again: the versions are deleted.
* The AVIF and WebP copies are made from the originals; a copy that is not smaller than the compressed version is not served.

**Optional: shrink oversized originals**

Images larger than WordPress' big image threshold (2560 pixels), for example those uploaded before WordPress 5.3 or while the threshold was off, can be shrunk the way WordPress shrinks big uploads itself: a smaller file is made next to the original (photo.jpg gets photo-scaled.jpg) and becomes the image's file, and the original is kept as it is, as the "original image" WordPress makes sizes from. Older posts that have the original's address get the smaller file. "Put the original back" in the health scan makes the original the image's file again.

= Where the work runs =

* **Automatic (recommended):** your server does what its image library can (for example WebP copies), and the browser does the rest.
* **This browser:** everything runs in the browser of whoever has a Media Library page or the Converter Studio page open.
* **This server:** the plugin uses your server's own image library when it can (GD or Imagick, through WordPress). It does images. New uploads get their copies while they upload (a few seconds at most; large images wait for the queue); bulk runs work in short steps while the plugin's page is open, at most two at a time. Many hosts have no AVIF support in their image library; the plugin says so and the browser can do AVIF instead. An administrator can turn the server engine off entirely in the settings.
* **Desktop app (optional, free):** the Converter Studio app for Windows, macOS and Linux, downloaded from [converter.studio/download](https://converter.studio/download). "Do it with the desktop app" opens it; the first time, the app asks you on your computer before it connects. It works through the queue and stops when it is done: it does not run in the background or start with your computer. It makes PDFs from Word, Excel and PowerPoint files with LibreOffice. The app has no limit on how many files it converts and needs no credits, but it has its own free size limits: 500 MB per file, plus two files up to 1 GB and one up to 2 GB each calendar month. The app applies them with converter.studio (see External services), not this plugin; a converter.studio plan removes them.

Each engine follows the same rules: the same quality settings, no copy larger than its original, the original files never changed. On the server, compression uses WordPress' image editor: with GD (no colour profiles, no camera data) some photos are left to the browser or the desktop app, and PNGs need Imagick.

= How it works, honestly =

* Work in the browser runs while a Media Library page or the Converter Studio page is open. Keep that tab open while a big batch runs; if you close it, the queue waits on your site and continues the next time.
* New uploads are queued and converted while one of those pages is open (or on the server while they upload, when it can). Uploads that arrive while nobody is in the admin (from apps, forms or other authors) wait for the next visit when the server cannot do them.
* In the browser, HEIC photos need a browser that can decode them: Safari, or Chrome and Edge on a Mac, or on Windows with HEVC support. Linux browsers and Firefox cannot; the plugin says so and leaves those photos queued for a browser (or the desktop app) that can.
* Files kept on another domain (a CDN or a cloud storage plugin) usually cannot be read by the browser or the desktop app; those stay as they are.
* Office documents become PDFs only with the desktop app: browsers and web servers cannot.

= External services =

This plugin connects to no external service. Everything it runs ships inside it, and it sends nothing to converter.studio or anyone else. It shows links to converter.studio (the desktop app's download page, its plans, Converter Studio Pro); nothing is sent until you click one.

The optional Converter Studio desktop app is a separate program, not part of this plugin. It uses one service, converter.studio, run by Converter Studio, for its own free size limits (files over 500 MB):

* What it asks: how many large files (over 500 MB) it may still convert this month. It asks for your converter.studio account if you are signed in to the app, otherwise for an anonymous identifier converter.studio gave the app on this computer.
* What it sends: after it converts a file over 500 MB, that file's size, so it is counted. No file, file name or anything about your site (its address, users or media) is sent. If converter.studio cannot be reached, the app keeps the count on your computer.
* When: each time the app starts working through your site, and after each file over 500 MB it converts.
* Your files go only between your site and your computer: the app downloads them from your site, converts them on your computer and uploads the results back to your site.
* converter.studio [terms of service](https://converter.studio/terms) and [privacy policy](https://converter.studio/privacy).

= Privacy =

Converter Studio collects no data. Files go only between your browser (or the desktop app on your computer) and your own site, or stay on your server.

The desktop app connects with a key that only works for this plugin's conversion routes, as the user who connected it, and it asks you on your computer before it connects, naming that account. Settings → Connected desktop apps lists every app (and each user sees their own on the plugin's page), each with Disconnect; a key unused for 90 days stops working by itself. The app connects only to sites on HTTPS (or to a test site on the same computer).

= Converter Studio Pro =

Everything in this plugin is free, with no limits of its own. [Converter Studio Pro](https://converter.studio/wordpress) is a separate plugin that comes with converter.studio All Apps, Pro and Premium, for any number of sites. It adds:

* **iPhone videos to MP4:** MOV and HEVC videos that Chrome and Firefox cannot play become H.264 MP4s with AAC sound and a poster image, at most 1080p and made to fit your upload limit. Before they upload and for the videos already in your library: in the browser, with the desktop app (any video, including 4K), on your own server with ffmpeg, or on converter.studio.
* **Conversion in the background:** no page has to stay open; uploads from apps, forms, other authors and imports are converted as they arrive.
* **converter.studio as an engine** for what your host cannot do (AVIF, HEIC photos, video, Office documents to PDF), with your plan's credits.
* **WP-CLI commands** and updates from converter.studio.

Compare Free and Pro, and get Pro: [converter.studio/wordpress](https://converter.studio/wordpress).

= Source code and libraries =

The JavaScript in `dist/` is built from the readable source in `src/` with `tools/build.mjs` (esbuild, not minified): run `npm ci && npm run build` in the plugin folder. The four `.wasm` files in `dist/` are the unmodified encoders published on npm by jSquash, copied by that build; their source and build scripts are public:

* `avif_enc.wasm`: `@jsquash/avif` 2.1.1, libavif and libaom ([jSquash source and build](https://github.com/jamsinclair/jSquash/tree/main/packages/avif), [libavif](https://github.com/AOMediaCodec/libavif), [libaom](https://aomedia.googlesource.com/aom/)).
* `webp_enc.wasm`: `@jsquash/webp` 1.5.0, libwebp ([jSquash source and build](https://github.com/jamsinclair/jSquash/tree/main/packages/webp), [libwebp](https://chromium.googlesource.com/webm/libwebp)).
* `mozjpeg_enc.wasm`: `@jsquash/jpeg` 1.6.0, MozJPEG 3.3.1 ([jSquash source and build](https://github.com/jamsinclair/jSquash/tree/main/packages/jpeg), [MozJPEG](https://github.com/mozilla/mozjpeg)).
* `squoosh_oxipng_bg.wasm`: `@jsquash/oxipng` 2.3.0, OxiPNG 9.1.1 ([jSquash source and build](https://github.com/jamsinclair/jSquash/tree/main/packages/oxipng), [OxiPNG](https://github.com/shssoichiro/oxipng)).

Bundled libraries:

* [jSquash](https://github.com/jamsinclair/jSquash) AVIF, WebP, JPEG and PNG encoders, Apache License 2.0, with libavif, libaom, libwebp, MozJPEG, OxiPNG and libdeflate compiled to WebAssembly (BSD, IJG, zlib and MIT licences; libaom and libwebp also carry patent grants). This software is based in part on the work of the Independent JPEG Group. Because the Apache License 2.0 is compatible with the GPL version 3 but not version 2, the plugin is licensed GPLv3 or later.
* [Mediabunny](https://mediabunny.dev) for reading video files (poster images), Mozilla Public License 2.0. Its unmodified source is on npm (`mediabunny` 1.66.4) and [GitHub](https://github.com/Vanilagy/mediabunny).
* The HEIC container parser is adapted from WordPress' own `@wordpress/upload-media` package (GPLv2 or later).

The plugin's own licence, the GNU General Public License version 3, is in `license.txt`; the bundled libraries' licence texts are in `dist/licenses/`. No HEVC decoder is included: HEIC photos are decoded by the browser and the operating system.

== Installation ==

1. Install and activate the plugin from Plugins → Add New.
2. Open Media → Converter Studio (a notice links there too). The welcome screen asks whether visitors should get compressed versions of your JPEG and PNG images; choose, and press "Save and start".
3. Keep the page open while the library is converted, or run the health scan to see what else it finds.

== Frequently Asked Questions ==

= Does it send my files anywhere? =

No. With the browser engine, your browser downloads each original from your own site, converts it and uploads the result back to your site. With the server engine the files never leave your server. With the desktop app they go only between your site and your computer. The plugin itself contacts no other server. The desktop app, if you use it, also checks its free allowance for files over 500 MB with converter.studio: it sends the sizes of such files it converts, never a file, a file name or anything about your site (see External services).

= Are there any limits? =

Not in the plugin: no credits, no quota, no limit on how many images or files it converts, in the browser or on your server. Each result is uploaded back to your site, so it has to fit your site's upload limit like any upload. The desktop app converts as many files as you like, up to 500 MB each, plus two files up to 1 GB and one up to 2 GB each month for free; a converter.studio plan removes those size limits.

= Do I need the desktop app? =

No, it is optional and free. It is the fastest way through a large library, it converts any video for Converter Studio Pro, and it is the only engine that makes PDFs from Office documents. Download it from [converter.studio/download](https://converter.studio/download).

= Why must a page stay open? =

The browser engine works inside the page: it converts while a Media Library page or the Converter Studio page is open, and that is what lets it work on any hosting, even without image libraries on the server. The server engine converts new uploads as they arrive, but its runs over the whole library are also driven by the open page, in short steps. The desktop app needs no page open. Conversion with no page open at all (in the background) is a Converter Studio Pro feature.

= My visitors still get JPEGs. =

Clear your page cache after the first conversion. If it still happens, the plugin's page tells you when your web server sends .avif files with the wrong type and how to fix it.

= Does it convert iPhone videos? =

The free plugin lists the iPhone videos (MOV, HEVC) that Chrome and Firefox cannot play, and gives videos a poster image. Converting them to MP4 comes with [Converter Studio Pro](https://converter.studio/wordpress).

= Will compression lower the quality of my photos? =

Only in the compressed versions, and only as much as the quality setting allows, once. MozJPEG at Balanced looks the same as the original to most eyes; choose Higher if you want more margin. Photos already compressed to that quality or lower are not touched, PNGs lose nothing, and your original files are never changed: one image or the whole library can use them again at any time.

= How much space do the compressed versions take? =

As much as the compressed files, on top of the originals, which are kept as they are. The Overview shows the sizes before and after.

= How do I undo everything? =

Media → Converter Studio → Remove all copies deletes every AVIF and WebP file the plugin made, and "Use all originals again" deletes every compressed version. Shrunk images get their original back with "Put the original back" in the health scan. Uninstalling the plugin also deletes the copies and the compressed versions (on every site of a network); it keeps the JPEGs made from HEIC photos and the smaller files of shrunk images, whose originals WordPress keeps as it keeps those of its own scaled images. After removing copies or versions, clear your page cache and CDN: pages they saved earlier still point at them.

= What about the block editor? =

Images and videos you add there are queued after they upload and converted while a Media Library or Converter Studio page is open. In the media library window (the "Media Library" button), HEIC photos are converted before they upload.

== Screenshots ==

1. Overview: the library converting in this browser, who converts, and the savings.
2. The welcome screen: compressed versions of your JPEG and PNG files, or the originals as they are.
3. Media health scan: HEIC photos, big GIFs, images without AVIF copies and images not compressed yet, each with a fix, and the iPhone videos browsers cannot play.
4. An image's details: what its compressed versions save, with a button that serves the originals again.
5. Settings: copy format, quality, compression, and what happens to new uploads.

== Changelog ==

= 1.0.3 =
* Every video gets a poster image, MOV and HEVC ones too (in a browser that can decode them).
* Converting videos to MP4 is entirely in Converter Studio Pro, a separate plugin; if you use it, update it to 1.1.
* The one-time upgrade routine for 1.0.0 and 1.0.1, which were offered only on converter.studio, is removed.
* An action on an image changes only the attachments the user may edit, also when other attachments (other languages) share its file.
* Desktop app: an app disconnected while it is working stays disconnected; apps unused for 90 days are no longer listed.
* Multisite: the welcome screen's choices start on the site where they were made.
* Sites that keep uploads without year and month folders get their AVIF and WebP copies served.
* The server engine keeps its temporary files in a folder of its own inside WordPress' temporary folder, and cleans up only there.
* WordPress' admin file functions are loaded only where a request has not loaded them, right before they are used.
* The plugin's licence text (GNU GPL version 3) ships in `license.txt`.
* Mediabunny (reading videos for poster images) updated to 1.66.4.

= 1.0.2 =
* Original files are never changed any more. Compression makes new files, compressed versions in `wp-content/uploads/converter-studio/compressed/`, which are served instead of the originals in posts (also where an older post has the original's address), featured images and galleries. "Use the originals again" deletes them; there are no backups any more.
* Shrinking an oversized image works as WordPress' own scaling of big uploads: a smaller "-scaled" file becomes the image's file and the original is kept as it is. Older posts that have the original's address get the smaller file.
* The media health scan lists only the files the user may edit, and the Overview checks the web server's file types with one of the user's own images.
* Readme: what the plugin sends (nothing), what the optional desktop app asks converter.studio and when, with its terms and privacy policy.

= 1.0.1 =
* WooCommerce: the main image of a variable product's gallery is served as it is, without `<picture>`, so picking a variation changes the picture again (WooCommerce's variation script changes only the `<img>`, and the `<source>` kept showing the product's own image). All other images keep their copies.
* For developers: the `converter_studio_wrap_image` filter (whether an image is served in `<picture>`) and `ConverterStudio\Delivery::copies()` (the copies served for an image's URLs).

= 1.0.0 =
* First release: AVIF and WebP copies with `<picture>`, HEIC to JPEG, poster images for videos, media health scan, optional shrinking of oversized originals.
* Optional compression of the original JPEG and PNG files and all their sizes: MozJPEG for JPEGs, lossless OxiPNG for PNGs. Camera data is removed by default (the colour profile stays); every file is backed up and can be put back, one image or the whole library.
* A welcome screen asks whether to compress originals, and whether to convert the library and shrink oversized images; until you choose (or dismiss it), a notice leads there.
* Three engines: this browser, this server (its own image library, for images) and the optional Converter Studio desktop app, with Automatic as the default. Each option shows its pros, its cons and whether it works on your site.
* Office documents (Word, Excel, PowerPoint, OpenDocument, RTF) to PDF with the desktop app.

== Upgrade Notice ==

= 1.0.3 =
Every video gets a poster image. If you use Converter Studio Pro, update it to 1.1 along with this version: converting videos to MP4 is entirely in Pro now.

= 1.0.2 =
Your original files are never changed any more: compressed and shrunk images get new files.

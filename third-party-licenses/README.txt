Licence texts for code compiled into the bundled WebAssembly encoders, which the npm packages do not
ship themselves. tools/build.mjs copies them into dist/licenses/ next to the packages' own licences.

- dist/avif_enc.wasm (from @jsquash/avif 2.1.1, Squoosh's build):
  - libavif 1.0.1: libavif-LICENSE.txt
    (https://github.com/AOMediaCodec/libavif/blob/v1.0.1/LICENSE)
  - libaom 3.7.0 (the encoder names itself "AOMedia Project AV1 Encoder v3.7.0"): libaom-LICENSE.txt and
    libaom-PATENTS.txt
    (https://aomedia.googlesource.com/aom/+/refs/tags/v3.7.0/LICENSE and PATENTS)
- dist/webp_enc.wasm (from @jsquash/webp 1.5.0): libwebp, whose BSD licence ships with the package
  (codec/LICENSE.codec.md, copied as libwebp-LICENSE.txt), and libwebp-PATENTS.txt
  (https://github.com/webmproject/libwebp/blob/v1.3.2/PATENTS)
- dist/mozjpeg_enc.wasm (from @jsquash/jpeg 1.6.0): MozJPEG 3.3.1 (it names itself "mozjpeg version 3.3.1"),
  built on libjpeg-turbo, whose licences ship with the package (codec/LICENSE.codec.md, copied as
  mozjpeg-LICENSE.txt); the IJG licence it refers to is mozjpeg-README-ijg.txt
  (https://github.com/mozilla/mozjpeg/blob/v3.3.1/README.ijg). As that licence asks: this software is based
  in part on the work of the Independent JPEG Group.
- dist/squoosh_oxipng_bg.wasm (from @jsquash/oxipng 2.3.0): OxiPNG 9.1.1, whose MIT licence ships with the
  package (codec/LICENSE.codec.md, copied as oxipng-LICENSE.txt), with libdeflate 1.20 compiled in:
  libdeflate-LICENSE.txt (https://github.com/ebiggers/libdeflate/blob/v1.20/COPYING).

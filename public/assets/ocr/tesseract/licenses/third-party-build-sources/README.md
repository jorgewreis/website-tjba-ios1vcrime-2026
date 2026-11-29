# OCR build source license texts

These files are copies from revisions referenced by the `tesseract.js-core` 7.0.0 build source tree. They are collected for redistribution review; their presence does not prove which components are embedded in the selected LSTM WASM or that its notices are complete. The source URLs and SHA-256 values below identify bytes retrieved on 28–29 November 2026.

| File | Source | SHA-256 |
| --- | --- | --- |
| `leptonica.txt` | [Leptonica license](https://github.com/DanBloomberg/leptonica/blob/4af068b56a9674da915debea4ed7e1b9885b17e8/leptonica-license.txt) | `87829abb5bbb00b55a107365da89e9a33f86c4250169e5a1e5588505be7d5806` |
| `giflib.txt` | [GIFLIB COPYING](https://github.com/mirrorer/giflib/blob/fa37672085ce4b3d62c51627ab3c8cf2dda8009a/COPYING) | `0c9b7990ecdca88b676db232c226548ac408b279f550d424d996f0d83591dd8e` |
| `tesseract.txt` | [Tesseract license](https://github.com/Balearica/tesseract/blob/2a9c1c49c360462733c386d2a44fcd22c4e21411/LICENSE) | `cfc7749b96f63bd31c3c42b5c471bf756814053e847c10f3eb003417bc523d30` |
| `openlibm.md` | [OpenLibm licenses](https://github.com/JuliaMath/openlibm/blob/ae2d91698508701c83cab83714d42a1146dccf85/LICENSE.md) | `b1843fbf5b03f519a5f0a44fce751bdd1022ae7148614923f9d6293e17a18b17` |
| `zlib-readme.txt` | [zlib README and license](https://github.com/madler/zlib/blob/21767c654d31d2dccdde4330529775c6c5fd5389/README) | `fc2c3368901700f0acdeb1d8afeaca5923296768ec6824ecdf627aac396001fd` |
| `libwebp.txt` | [libwebp COPYING](https://github.com/webmproject/libwebp/blob/20ef03ee351d4ff03fc5ff3ec4804a879d1b9d5c/COPYING) | `5aec868f669e384a22372a4e8a1a6cd7d44c64cd451f960ca69cc170d1e13acf` |
| `libwebp-PATENTS` | [libwebp PATENTS](https://github.com/webmproject/libwebp/blob/20ef03ee351d4ff03fc5ff3ec4804a879d1b9d5c/PATENTS) | `cc3273e0694ea5896145e0677699b53471b03ea43021ddc50e7923fbb9f5023c` |
| `libjpeg-readme.txt` | [libjpeg README](https://github.com/LuaDist/libjpeg/blob/6c0fcb8ddee365e7abc4d332662b06900612e923/README) | `c791da525733040e622ed257c7b096b8f5191b332604ead0c6bc2b54cbd8e0d1` |
| `libpng.txt` | [libpng LICENSE](https://github.com/pnggroup/libpng/blob/a37d4836519517bdce6cb9d956092321eca3e73b/LICENSE) | `33ba4e187d8b0c8d7ab2bc2e522bb095219e03089e9aa0122b4fb9eb2b7de82b` |
| `libtiff-mirror.txt` | [libtiff COPYRIGHT at pinned commit, public mirror](https://github.com/libsdl-org/libtiff/blob/b51bb157123264e26d34c09cc673d213aea61fc7/COPYRIGHT) | `fbd6fed7938541d2c809c0826225fc85e551fdbfa8732b10f0c87e0847acafd7` |
| `emscripten-4.0.15.txt` | [Emscripten 4.0.15 license](https://github.com/emscripten-core/emscripten/blob/4.0.15/LICENSE) | `620a78084fc7ca97c0b5dea9abf891f3ffcadfdbf305276f099c9c4e12fc1d86` |
| `musl-emscripten-4.0.15.txt` | [musl COPYRIGHT in Emscripten 4.0.15](https://github.com/emscripten-core/emscripten/blob/4.0.15/system/lib/libc/musl/COPYRIGHT) | `f9bc4423732350eb0b3f7ed7e91d530298476f8fec0c6c427a1c04ade22655af` |
| `libcxx-emscripten-4.0.15.txt` | [libc++ license in Emscripten 4.0.15](https://github.com/emscripten-core/emscripten/blob/4.0.15/system/lib/libcxx/LICENSE.TXT) | `539dd7aed86e8a4f12cbdd0e6c50c189c7d74847e4fecc64ce2c6ee3a01da38b` |
| `libcxxabi-emscripten-4.0.15.txt` | [libc++abi license in Emscripten 4.0.15](https://github.com/emscripten-core/emscripten/blob/4.0.15/system/lib/libcxxabi/LICENSE.TXT) | `e2b35be49f7284a45b7baca8fc7b3ab7440e7902392b2528a457816b5bb2a15c` |
| `libcxx-emscripten-4.0.15-CREDITS.txt` | [libc++ credits in Emscripten 4.0.15](https://github.com/emscripten-core/emscripten/blob/4.0.15/system/lib/libcxx/CREDITS.TXT) | `054e099bf5954c8821b880f5751d2fbf221bf43cf7c57ac1c2c5ff6263d6d9c3` |
| `libcxxabi-emscripten-4.0.15-CREDITS.txt` | [libc++abi credits in Emscripten 4.0.15](https://github.com/emscripten-core/emscripten/blob/4.0.15/system/lib/libcxxabi/CREDITS.TXT) | `a259fff28a51623f14917dd68f97f3af7804984087ddc1bfd8196d08ebb75b83` |

The libtiff source points to GitLab, whose raw URL returned HTTP 403 to the local client; its text above was obtained from a public mirror at the same commit. A web-rendered view of the [official COPYRIGHT](https://gitlab.com/libtiff/libtiff/-/raw/b51bb157123264e26d34c09cc673d213aea61fc7/COPYRIGHT) was compared textually on 29 November 2026, but byte identity remains unverified. Emscripten is a build tool here; inclusion of its runtime and any additional compiler/runtime notices in the distributed binary remains unverified. See the upstream [build tree](https://github.com/naptha/tesseract.js-core/tree/v7.0.0/third_party) and [license discussion](https://github.com/naptha/tesseract.js-core/issues/44).

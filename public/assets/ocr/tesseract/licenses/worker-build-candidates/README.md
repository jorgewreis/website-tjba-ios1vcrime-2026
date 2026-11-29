# Candidate source licenses for the Tesseract.js worker

The pinned `worker.min.js` retains abbreviated upstream notices naming buffer, ieee754, regenerator-runtime, and zlib.js. The [Tesseract.js v7.0.0 source lockfile](https://github.com/naptha/tesseract.js/blob/v7.0.0/package-lock.json) lists the versions below. These files are byte copies of package licenses except is-url, whose npm tarball has no license file and whose text was obtained from the upstream revision identified below. For the nine families, relevant source files embedded in the published worker sourcemap were compared byte for byte with the lockfile's npm packages; those source files match. The source map is evidence of included source, not an independently reproduced build or proof that no other versions or components are included. This is not a complete bundle or WASM notice inventory.

| Candidate | Package source | License file SHA-256 |
| --- | --- | --- |
| buffer 6.0.3 | [npm tarball](https://registry.npmjs.org/buffer/-/buffer-6.0.3.tgz) | `06bafa45fdad2579ba0e43b0c9b2c6290287c99c4203c300254a462b38a307f6` |
| ieee754 1.2.1 | [npm tarball](https://registry.npmjs.org/ieee754/-/ieee754-1.2.1.tgz) | `18d45466ba3253deae04667e267a91ea8de8548f18c1125264d1c9db28194cc1` |
| regenerator-runtime 0.13.11 | [npm tarball](https://registry.npmjs.org/regenerator-runtime/-/regenerator-runtime-0.13.11.tgz) | `51887a3d47051ac2fce1210562e5b9fe0830a8a8fabeb272c2d586eeb18a05fd` |
| zlibjs 0.3.1 | [npm tarball](https://registry.npmjs.org/zlibjs/-/zlibjs-0.3.1.tgz) | `131afe3f7bdce1698beb292fb8de1a968de01bce876122a60ef5db230471c866` |
| base64-js 1.5.1 | [npm tarball](https://registry.npmjs.org/base64-js/-/base64-js-1.5.1.tgz) | `5b37224c080cdcc97c871ada971c224e9926370fe74f11b539aa1cf9f3b1aca1` |
| bmp-js 0.1.0 | [npm tarball](https://registry.npmjs.org/bmp-js/-/bmp-js-0.1.0.tgz) | `9f165f5bd2b462122cacb8c6dc32028be1abb4d8ad0322e9a332f30b2ebdb833` |
| idb-keyval 6.2.1 | [npm tarball](https://registry.npmjs.org/idb-keyval/-/idb-keyval-6.2.1.tgz) | `20c27d6339619eeb3113cb865d4e98a3f559e52964fc75caea9cb5fa72674565` |
| is-url 1.2.4 | [upstream license at d204828](https://github.com/segmentio/is-url/blob/d20482833e861b9a0c5bb3712dfe232efa75c87c/LICENSE-MIT) | `80957b522b0ea4ce24290953d74d818220c804d1f42cad02b8d7da1c12ce1fc1` |
| wasm-feature-detect 1.8.0 | [npm tarball](https://registry.npmjs.org/wasm-feature-detect/-/wasm-feature-detect-1.8.0.tgz) | `bcf29b4fd3ec2cb5f9d40a0866da446f6da62170d2ccedf4aeca9cf9406dd20c` |

The worker sourcemap from the `tesseract.js@7.0.0` tarball has SHA-256 `5cfacf7eb569f0e6e6302a7f045b2d76a2161b537230b90de790b81f5563fd7f`. The original `.LICENSE.txt` files remain alongside the bundles. Confirm the complete build dependencies and applicable attribution obligations before production redistribution.

# PDF Intelligence browser dependencies

These pinned assets are served by the application so the PDF and its extracted text are not exposed to a public script CDN in the experimental page.

| Asset | Package | License and notices | Downloaded package SHA-256 |
| --- | --- | --- | --- |
| `pdfjs/3.11.174/pdf.min.js`, `pdf.worker.min.js`, `cmaps/`, `standard_fonts/` | `pdfjs-dist@3.11.174` | Apache-2.0 in `pdfjs/3.11.174/LICENSE`; CMap and font notices are preserved in their respective directories. | `11402926f38e7d5c71e63f4c3fdcfcb9172afd5bd202900994cecfa8ee7a98c4` |
| `pdfjs/6.5.438/build/*.mjs`, `build/*.js`, `pdfjs-bootstrap.mjs`, `pdfjs-bootstrap.js`, `cmaps/`, `standard_fonts/`, `wasm/` | `pdfjs-dist@6.5.438` | Apache-2.0 in `pdfjs/6.5.438/LICENSE`; the `build/*.js` files are byte-for-byte copies of upstream ES modules with an extension served as JavaScript by the production host; the `.js` bootstrap imports that copy. Decoder/WASM notices are preserved in `pdfjs/6.5.438/wasm/`. | `7461aefcd27c4ef0dd76f9ca5760f09466eb6b3f934432670c12132e7b3d6faa` |
| `jszip/3.10.1/jszip.min.js` | `jszip@3.10.1` | Dual licensed MIT or GPL-3.0; MIT license is in `jszip/3.10.1/LICENSE.markdown`. | `5117f4a2a645aeb307bf3b829c575ad58135cc97e75291e594532ab5b5b21b23` |

The SHA-256 values identify the npm tarballs downloaded for this candidate. This inventory is not legal approval. Review redistribution terms and all bundled notices before production publication.

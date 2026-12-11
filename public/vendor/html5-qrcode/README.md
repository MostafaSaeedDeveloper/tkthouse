# html5-qrcode 2.3.9 (vendored)

The website scanner (`resources/views/admin/tickets/scanner.blade.php`) loads this copy instead of the unpinned
`https://unpkg.com/html5-qrcode`, which always served the latest release.

- Source: npm `html5-qrcode@2.3.9`, file `html5-qrcode.min.js` (Apache-2.0, see LICENSE).
- npm tarball integrity: `sha512-ZzaXRSeaFpdjzaqMpGPEsBLe3eQx+1hpjyFQMhzLcQ/vgdZ1TqAxrtr9tftcRTeAmi7ajfIR1gqups+NN0Kf9w==`
- File sha256: `d7c61ee19e11825c732253fdddd109c20867effd5bf707d1ebc521f0136aa810`
- Subresource integrity used in the page: `sha384-8GEJdirt7OvFgxhruTRoBm/DjHR65UAExCYejP7ePTa5Pk+iF2/UNJdpS4sZvmLj`
- 2.3.9 is the version unpkg was already serving to the live scanner (published 2026-12-06). Its source differs from
  2.3.8 only in defensive DOM checks and error-message handling; no network, storage or script-loading code was added.

To upgrade: download the exact version from npm, review the diff, replace the file, update the version in the file
name, the `integrity` attribute and this README, then test on the real scanner devices.

'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { findInstalledChromium } = require('./playwright-runtime.cjs');

const root = fs.mkdtempSync(path.join(os.tmpdir(), 'playwright-runtime-'));
const previousBrowsersPath = process.env.PLAYWRIGHT_BROWSERS_PATH;
const chromium = { executablePath: () => path.join(root, 'missing', 'chrome') };

function addExecutable(relativePath) {
  const file = path.join(root, relativePath);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.writeFileSync(file, 'synthetic executable');
  return file;
}

try {
  process.env.PLAYWRIGHT_BROWSERS_PATH = root;
  const legacy = addExecutable(path.join('chromium-1255', 'chrome-linux', 'headless_shell'));
  assert.equal(findInstalledChromium(chromium, { platform: 'linux' }), legacy);

  fs.rmSync(path.join(root, 'chromium-1255'), { recursive: true, force: true });
  const current = addExecutable(path.join('chromium_headless_shell-1300', 'chrome-headless-shell-linux64', 'chrome-headless-shell'));
  assert.equal(findInstalledChromium(chromium, { platform: 'linux' }), current);

  const fullBrowser = addExecutable(path.join('chromium-1400', 'chrome-linux64', 'chrome'));
  assert.equal(findInstalledChromium(chromium, { platform: 'linux', headless: false }), fullBrowser);
  console.log('PASS runtime browser cache: legacy headless_shell, current headless-shell and full Chromium');
} finally {
  if (previousBrowsersPath === undefined) delete process.env.PLAYWRIGHT_BROWSERS_PATH;
  else process.env.PLAYWRIGHT_BROWSERS_PATH = previousBrowsersPath;
  fs.rmSync(root, { recursive: true, force: true });
}

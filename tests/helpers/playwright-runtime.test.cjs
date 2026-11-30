'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { findInstalledChromium, loadPlaywright } = require('./playwright-runtime.cjs');

const root = fs.mkdtempSync(path.join(os.tmpdir(), 'playwright-runtime-'));
const previousBrowsersPath = process.env.PLAYWRIGHT_BROWSERS_PATH;
const previousChromiumBin = process.env.CHROMIUM_BIN;
const previousPlaywrightModule = process.env.PLAYWRIGHT_MODULE;
const previousCodexNodePath = process.env.CODEX_MCP_NODE_PATH;
const chromium = { executablePath: () => path.join(root, 'missing', 'chrome') };

function addExecutable(relativePath) {
  const file = path.join(root, relativePath);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.writeFileSync(file, 'synthetic executable');
  return file;
}

try {
  const fixtureRepo = path.join(root, 'fixture-repo');
  const installedCore = path.join(fixtureRepo, 'tests', 'ata', 'node_modules', 'playwright-core');
  fs.mkdirSync(installedCore, { recursive: true });
  fs.writeFileSync(path.join(installedCore, 'package.json'), JSON.stringify({ name: 'playwright-core', main: 'index.js' }));
  fs.writeFileSync(path.join(installedCore, 'index.js'), "module.exports = { chromium: { launch() {}, executablePath() { return process.env.CHROMIUM_BIN; } } };\n");
  const installedBrowser = addExecutable(path.join('fixture-browser', 'chrome.exe'));
  process.env.CHROMIUM_BIN = installedBrowser;
  delete process.env.PLAYWRIGHT_MODULE;
  delete process.env.CODEX_MCP_NODE_PATH;

  const detected = loadPlaywright({ baseDir: path.join(fixtureRepo, 'tests', 'ui'), repoRoot: fixtureRepo });
  assert.equal(detected.__repoResolvedPath, path.join(installedCore, 'index.js'));
  assert.equal(detected.chromium.__repoExecutableFallback, true);
  assert.deepEqual(detected.__repoRuntimeStatus, {
    package: 'installed',
    packagePath: path.join(installedCore, 'index.js'),
    browser: 'installed',
    browserPath: installedBrowser
  });

  // A globally resolvable package must not shadow the nested package shipped
  // with the repository under test. Use a fresh Node process so NODE_PATH is
  // part of Node's initial module search paths.
  const globalNodeModules = path.join(root, 'global-node-modules');
  const globalPlaywright = path.join(globalNodeModules, 'playwright');
  fs.mkdirSync(globalPlaywright, { recursive: true });
  fs.writeFileSync(path.join(globalPlaywright, 'package.json'), JSON.stringify({ name: 'playwright', main: 'index.js' }));
  fs.writeFileSync(path.join(globalPlaywright, 'index.js'), "module.exports = { chromium: { launch() {}, executablePath() { return process.env.CHROMIUM_BIN; } } };\n");
  const helperPath = path.resolve(__dirname, 'playwright-runtime.cjs');
  const script = `const { loadPlaywright } = require(${JSON.stringify(helperPath)}); const value = loadPlaywright({ repoRoot: ${JSON.stringify(fixtureRepo)} }); process.stdout.write(value.__repoResolvedPath);`;
  const resolvedWithGlobalFallback = execFileSync(process.execPath, ['-e', script], {
    encoding: 'utf8',
    env: { ...process.env, NODE_PATH: globalNodeModules, CHROMIUM_BIN: installedBrowser, PLAYWRIGHT_MODULE: '' }
  });
  assert.equal(resolvedWithGlobalFallback, path.join(installedCore, 'index.js'));
  delete process.env.CHROMIUM_BIN;

  process.env.PLAYWRIGHT_BROWSERS_PATH = root;
  const legacy = addExecutable(path.join('chromium-1255', 'chrome-linux', 'headless_shell'));
  assert.equal(findInstalledChromium(chromium, { platform: 'linux' }), legacy);

  fs.rmSync(path.join(root, 'chromium-1255'), { recursive: true, force: true });
  const current = addExecutable(path.join('chromium_headless_shell-1300', 'chrome-headless-shell-linux64', 'chrome-headless-shell'));
  assert.equal(findInstalledChromium(chromium, { platform: 'linux' }), current);

  const fullBrowser = addExecutable(path.join('chromium-1400', 'chrome-linux64', 'chrome'));
  assert.equal(findInstalledChromium(chromium, { platform: 'linux', headless: false }), fullBrowser);
  console.log('PASS Playwright detection: nested playwright-core and browser status; legacy and current Chromium caches');
} finally {
  if (previousBrowsersPath === undefined) delete process.env.PLAYWRIGHT_BROWSERS_PATH;
  else process.env.PLAYWRIGHT_BROWSERS_PATH = previousBrowsersPath;
  if (previousChromiumBin === undefined) delete process.env.CHROMIUM_BIN;
  else process.env.CHROMIUM_BIN = previousChromiumBin;
  if (previousPlaywrightModule === undefined) delete process.env.PLAYWRIGHT_MODULE;
  else process.env.PLAYWRIGHT_MODULE = previousPlaywrightModule;
  if (previousCodexNodePath === undefined) delete process.env.CODEX_MCP_NODE_PATH;
  else process.env.CODEX_MCP_NODE_PATH = previousCodexNodePath;
  fs.rmSync(root, { recursive: true, force: true });
}

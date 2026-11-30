'use strict';

const fs = require('node:fs');
const path = require('node:path');

function loadPlaywright({ moduleEnv, baseDir = process.cwd(), repoRoot = path.resolve(__dirname, '../..') } = {}) {
  const configured = [moduleEnv ? process.env[moduleEnv] : null, process.env.PLAYWRIGHT_MODULE].filter(Boolean);
  const candidates = [];
  for (const value of configured) {
    candidates.push(value);
    if (path.isAbsolute(value)) continue;
    // Preserve require() semantics for relative overrides in nested suites.
    for (const base of [baseDir, process.cwd(), path.resolve(__dirname, '..'), __dirname]) {
      candidates.push(path.resolve(base, value));
    }
  }
  // Some isolated suites install playwright-core under tests/ata instead of
  // adding Playwright to the repository root. Prefer these approved local
  // installations over a package that happens to be visible through the
  // caller's NODE_PATH or another ancestor checkout.
  for (const packageName of ['playwright', 'playwright-core']) {
    candidates.push(path.join(repoRoot, 'node_modules', packageName));
    candidates.push(path.join(repoRoot, 'tests', 'ata', 'node_modules', packageName));
  }

  // Codex desktop may provide Playwright next to its managed Node runtime,
  // outside this checkout. This keeps it out of the product dependencies.
  if (process.env.CODEX_MCP_NODE_PATH && fs.existsSync(process.env.CODEX_MCP_NODE_PATH)) {
    const runtimePath = process.env.CODEX_MCP_NODE_PATH;
    const runtimeDir = fs.statSync(runtimePath).isDirectory() ? runtimePath : path.dirname(runtimePath);
    candidates.push(path.join(runtimeDir, 'node_modules', 'playwright'));
    candidates.push(path.join(runtimeDir, 'node_modules', 'playwright-core'));
  }

  // Keep the normal Node resolution as a final fallback for environments
  // that intentionally provide Playwright globally.
  candidates.push('playwright', 'playwright-core');

  let lastError;
  let playwright;
  let resolvedPath;
  for (const candidate of candidates) {
    try {
      resolvedPath = require.resolve(candidate);
      playwright = require(candidate);
      break;
    } catch (error) {
      if (error.code !== 'MODULE_NOT_FOUND' && error.code !== 'ERR_PACKAGE_PATH_NOT_EXPORTED') throw error;
      lastError = error;
    }
  }
  if (!playwright?.chromium || typeof playwright.chromium.launch !== 'function') {
    throw new Error(`Playwright não encontrado ou sem Chromium. Defina ${moduleEnv || 'PLAYWRIGHT_MODULE'} ou instale o pacote no ambiente Node. ${lastError?.message || ''}`);
  }
  Object.defineProperty(playwright, '__repoResolvedPath', { value: resolvedPath, configurable: true });

  // The package version and cached browser revision can differ. Use the
  // package's browser when present; otherwise use an already installed one.
  const chromium = playwright.chromium;
  const executable = findInstalledChromium(chromium);
  if (!executable) {
    const error = new Error('Chromium não encontrado. Instale o browser compatível ou defina CHROMIUM_BIN/PLAYWRIGHT_BROWSERS_PATH; nenhum download foi iniciado.');
    error.code = 'PLAYWRIGHT_BROWSER_MISSING';
    throw error;
  }
  if (!fs.existsSync(executable)) {
    const error = new Error(`Executável Chromium configurado não existe: ${executable}`);
    error.code = 'PLAYWRIGHT_BROWSER_MISSING';
    throw error;
  }
  if (!chromium.__repoExecutableFallback) {
    const originalLaunch = chromium.launch.bind(chromium);
    chromium.launch = options => originalLaunch({ ...options, executablePath: options?.executablePath || executable });
    Object.defineProperty(chromium, '__repoExecutableFallback', { value: true });
  }
  Object.defineProperty(playwright, '__repoRuntimeStatus', {
    value: Object.freeze({
      package: 'installed',
      packagePath: resolvedPath,
      browser: 'installed',
      browserPath: executable
    }),
    configurable: true
  });
  return playwright;
}

function findInstalledChromium(chromium, { headless = true, platform = process.platform } = {}) {
  if (process.env.CHROMIUM_BIN) return process.env.CHROMIUM_BIN;
  const expected = chromium.executablePath();
  if (fs.existsSync(expected)) return expected;

  const roots = [
    process.env.PLAYWRIGHT_BROWSERS_PATH,
    process.env.LOCALAPPDATA && path.join(process.env.LOCALAPPDATA, 'ms-playwright'),
    process.env.HOME && path.join(process.env.HOME, '.cache', 'ms-playwright')
  ].filter(Boolean);
  const executablePaths = platform === 'win32'
    ? [path.join('chrome-win64', 'chrome.exe'), path.join('chrome-win', 'chrome.exe')]
    : platform === 'darwin'
      ? [path.join('chrome-mac', 'Chromium.app', 'Contents', 'MacOS', 'Chromium')]
      : [path.join('chrome-linux', 'chrome'), path.join('chrome-linux64', 'chrome')];
  const headlessShellPaths = platform === 'win32'
    ? [path.join('chrome-headless-shell-win64', 'chrome-headless-shell.exe')]
    : platform === 'darwin'
      ? [path.join('chrome-headless-shell-mac-arm64', 'chrome-headless-shell'), path.join('chrome-headless-shell-mac-x64', 'chrome-headless-shell')]
      : [path.join('chrome-headless-shell-linux64', 'chrome-headless-shell')];
  // Older Playwright releases package headless_shell alongside Chromium,
  // rather than in a separate chromium_headless_shell-* cache directory.
  const legacyHeadlessShellPaths = platform === 'win32'
    ? [path.join('chrome-win', 'headless_shell.exe')]
    : process.platform === 'darwin'
      ? [path.join('chrome-mac', 'headless_shell')]
      : [path.join('chrome-linux', 'headless_shell')];

  for (const root of roots) {
    if (!fs.existsSync(root)) continue;
    const revisions = fs.readdirSync(root)
      .filter(name => /^chromium-\d+$/.test(name))
      .sort((a, b) => Number(b.slice(9)) - Number(a.slice(9)));
    for (const revision of revisions) {
      for (const executable of executablePaths) {
        const candidate = path.join(root, revision, executable);
        if (fs.existsSync(candidate)) return candidate;
      }
      if (headless) {
        for (const executable of legacyHeadlessShellPaths) {
          const candidate = path.join(root, revision, executable);
          if (fs.existsSync(candidate)) return candidate;
        }
      }
    }
    if (headless) {
      const shellRevisions = fs.readdirSync(root)
        .filter(name => /^chromium_headless_shell-\d+$/.test(name))
        .sort((a, b) => Number(b.slice('chromium_headless_shell-'.length)) - Number(a.slice('chromium_headless_shell-'.length)));
      for (const revision of shellRevisions) {
        for (const executable of headlessShellPaths) {
          const candidate = path.join(root, revision, executable);
          if (fs.existsSync(candidate)) return candidate;
        }
      }
    }
  }
  return undefined;
}

module.exports = { loadPlaywright, findInstalledChromium };

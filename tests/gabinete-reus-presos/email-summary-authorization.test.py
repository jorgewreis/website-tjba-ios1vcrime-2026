from __future__ import annotations

import json
import os
import shutil
import subprocess
import tempfile
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
PHP = shutil.which("php")


def run_profile(profile: str) -> tuple[dict, str]:
    assert PHP, "PHP CLI is required"
    with tempfile.TemporaryDirectory(prefix="rei121-email-auth-") as temp:
        root = Path(temp)
        helpers = root / "app/helpers"
        api = root / "public/api/gabinete-reus-presos"
        service_dir = root / "app/services"
        helpers.mkdir(parents=True)
        api.mkdir(parents=True)
        service_dir.mkdir(parents=True)
        shutil.copy2(ROOT / "app/helpers/GabineteReusPresosEmailAuthorization.php", helpers)
        shutil.copy2(ROOT / "public/api/gabinete-reus-presos/send-revisao-resumo-email.php", api)

        (helpers / "ApiErrorReporter.php").write_text("""<?php
final class ApiErrorReporter {
  static function register($source) {}
  static function logUnexpected($exception, $source) {}
}
""", encoding="utf-8")
        (helpers / "ApiAccessGuard.php").write_text("""<?php
final class ApiAccessGuard {
  static function requireAccess(array $pages, bool $write = false): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$write) {
      http_response_code(403); echo json_encode(['error' => 'blocked by synthetic guard']); exit;
    }
  }
}
""", encoding="utf-8")
        (helpers / "Conection.php").write_text("""<?php
final class Conection {
  static function getInstance(): self { return new self(); }
  function getConnection() { file_put_contents(getenv('REI121_MARKER'), 'connection'); return (object)[]; }
}
""", encoding="utf-8")
        (helpers / "BootstrapHelper.php").write_text("<?php function bootstrapRequireTrustedPostRequest(): bool { return true; }\n", encoding="utf-8")
        (helpers / "UsuarioPerfisAutorizacao.php").write_text("""<?php
final class UsuarioPerfisAutorizacao {
  static function perfisDoUsuario(string $id): array { return explode(',', getenv('REI121_PROFILE') ?: ''); }
}
""", encoding="utf-8")
        (service_dir / "GabineteReusPresosRevisaoEmailService.php").write_text("""<?php
final class GabineteReusPresosRevisaoEmailService {
  function __construct($connection) {}
  function sendResumo(): array {
    file_put_contents(getenv('REI121_MARKER'), 'service-called');
    return ['success' => true, 'sent' => false, 'count' => 0, 'message' => 'synthetic'];
  }
}
""", encoding="utf-8")

        marker = root / "side-effects.txt"
        harness = root / "run.php"
        harness.write_text("""<?php
session_start(); $_SESSION['id_usuario'] = 'SYNTHETIC-USER'; $_SESSION['csrf_token']='csrf-sintetico'; $_SERVER['HTTP_X_CSRF_TOKEN']='csrf-sintetico'; http_response_code(200);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_HOST'] = 'example.invalid';
$_SERVER['HTTP_ORIGIN'] = 'https://example.invalid';
register_shutdown_function(static function () {
  file_put_contents(getenv('REI121_STATUS'), (string) http_response_code());
});
require getenv('REI121_ENDPOINT');
""", encoding="utf-8")
        env = os.environ.copy()
        env.update({
            "REI121_PROFILE": profile,
            "REI121_MARKER": str(marker),
            "REI121_STATUS": str(root / "status.txt"),
            "REI121_ENDPOINT": str(api / "send-revisao-resumo-email.php"),
        })
        result = subprocess.run([PHP, str(harness)], env=env, text=True, capture_output=True, check=False)
        assert result.returncode == 0, result.stderr
        status_path = root / "status.txt"
        status = int(status_path.read_text(encoding="utf-8")) if status_path.exists() else 200
        return {"status": status, "body": json.loads(result.stdout)}, marker.read_text(encoding="utf-8") if marker.exists() else ""


def test_summary_authorization_and_no_real_email() -> None:
    for profile in ("ADMIN", "CHEFIA", "MAGISTRADA"):
        result, side_effect = run_profile(profile)
        assert result["status"] == 200, (profile, result)
        assert result["body"]["success"] is True and result["body"]["sent"] is False, (profile, result)
        assert side_effect == "service-called", (profile, side_effect)

    for profile in ("DIRETORA", "SERVIDOR-GABINETE", "CONSULTOR", "ESTUDANTE", ""):
        result, side_effect = run_profile(profile)
        assert result["status"] == 403, (profile, result)
        assert result["body"]["success"] is False, (profile, result)
        assert side_effect == "", (profile, side_effect)


def test_ui_and_api_use_same_policy() -> None:
    view = (ROOT / "app/views/internal/gabinete-reus-presos-list.php").read_text(encoding="utf-8")
    endpoint = (ROOT / "public/api/gabinete-reus-presos/send-revisao-resumo-email.php").read_text(encoding="utf-8")
    assert "GabineteReusPresosEmailAuthorization::canSendSummary($perfisUsuario)" in view
    assert "GabineteReusPresosEmailAuthorization::canSendSummary($perfisUsuario)" in endpoint


if __name__ == "__main__":
    test_summary_authorization_and_no_real_email()
    test_ui_and_api_use_same_policy()
    print("PASS REI-121 synthetic email authorization (8 profiles), side-effect denial, and UI/API policy alignment")

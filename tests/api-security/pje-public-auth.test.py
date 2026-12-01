"""The opt-in PJe test proxy stays closed until a same-origin authenticated POST."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

root = Path(__file__).resolve().parents[2]


def run(endpoint: Path, prelude: str) -> subprocess.CompletedProcess:
    code = (
        "register_shutdown_function(function(){fwrite(STDERR,'STATUS:'.http_response_code());}); "
        + prelude
        + " require getenv('REI324_ENDPOINT');"
    )
    env = {key: os.environ[key] for key in ("PATH", "SystemRoot", "WINDIR", "TEMP", "TMP") if key in os.environ}
    env["REI324_ENDPOINT"] = str(endpoint)
    return subprocess.run(
        ["php", "-r", code],
        env=env,
        capture_output=True,
        text=True,
        encoding="utf-8",
        timeout=10,
    )


with tempfile.TemporaryDirectory(prefix="rei324-pje-auth-") as tmp:
    isolated = Path(tmp)
    endpoint = isolated / "public/api/pje-publico/search-processo.php"
    endpoint.parent.mkdir(parents=True)
    shutil.copyfile(root / "public/api/pje-publico/search-processo.php", endpoint)
    (isolated / "config").mkdir()
    (isolated / "config/config.php").write_text(
        "<?php function envValue($name,$default='') { return $default; }\n",
        encoding="utf-8",
    )
    (isolated / "config/security.php").write_text(
        "<?php final class Security { public static function isAuthenticated(): bool { return !empty($GLOBALS['rei324_auth']); } }\n",
        encoding="utf-8",
    )
    (isolated / "app/helpers").mkdir(parents=True)
    shutil.copyfile(root / "app/helpers/ApiErrorReporter.php", isolated / "app/helpers/ApiErrorReporter.php")

    disabled = run(endpoint, '$_SERVER["REQUEST_METHOD"]="GET"; $_GET=["healthcheck"=>"1"];')
    assert disabled.returncode == 0 and disabled.stderr == "STATUS:404", disabled.stderr
    assert json.loads(disabled.stdout)["error"] == "Consulta pública PJe de teste desabilitada neste ambiente."

    (isolated / "config/config.php").write_text(
        "<?php function envValue($name,$default='') { return $name === 'PJE_PUBLIC_TEST_PAGE_ENABLED' ? '1' : $default; }\n",
        encoding="utf-8",
    )
    cases = [
        ('$_SERVER["REQUEST_METHOD"]="GET";', 405, "Método não permitido."),
        (
            '$_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["HTTP_HOST"]="evil.test"; $_SERVER["HTTP_ORIGIN"]="http://127.0.0.1";',
            403,
            "Requisição inválida.",
        ),
        (
            '$_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["HTTP_HOST"]="127.0.0.1"; $_SERVER["HTTP_ORIGIN"]="http://127.0.0.1"; $GLOBALS["rei324_auth"]=false;',
            401,
            "Sessão expirada ou não autenticada.",
        ),
        (
            '$_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["HTTP_HOST"]="127.0.0.1"; $_SERVER["HTTP_ORIGIN"]="http://127.0.0.1"; $GLOBALS["rei324_auth"]=true; $_POST=["numero"=>"123"];',
            400,
            "Número do processo inválido. Forneça 20 dígitos sem pontuação.",
        ),
    ]
    for prelude, status, message in cases:
        result = run(endpoint, prelude)
        assert result.returncode == 0 and result.stderr == f"STATUS:{status}", (prelude, result.stderr, result.stdout)
        assert json.loads(result.stdout)["error"] == message, result.stdout
    print("PASS: proxy PJe de teste exige POST da mesma origem e sessão")

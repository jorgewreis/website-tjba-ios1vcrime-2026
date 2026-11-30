<?php
declare(strict_types=1);
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'djen-lock-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) throw new RuntimeException('Diretório de fixture indisponível.');
$id = bin2hex(random_bytes(16));
$helper = realpath(__DIR__ . '/../../app/helpers/ProcessoDataJudSessao.php');
require_once $helper;
session_save_path($dir);
session_id($id);
session_start();
$_SESSION['id_usuario']='fixture';
$token=ProcessoDataJudSessao::iniciar('P1','8007726-45.2026.8.05.0103');
$code = <<<'PHP'
session_save_path($argv[1]); session_id($argv[2]); session_start();
require $argv[3];
echo ProcessoDataJudSessao::bloqueado('P1','8007726-45.2026.8.05.0103') ? 'BLOCKED' : 'UNSAFE';
session_write_close();
PHP;
$pipes=[];
$child=proc_open([PHP_BINARY,'-r',$code,$dir,$id,$helper], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
if (!is_resource($child)) throw new RuntimeException('Não foi possível iniciar o segundo processo.');
fclose($pipes[0]);
try {
    usleep(300000);
    $status=proc_get_status($child);
    if (!$status['running']) throw new RuntimeException('Segunda requisição não aguardou a sessão.');
    session_write_close();
    $out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit=proc_close($child);
    if ($exit !== 0 || $out !== 'BLOCKED') throw new RuntimeException('Bloqueio concorrente falhou: ' . $err);
    echo "Sessão concorrente sintética: PASS\n";
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (is_resource($child)) { proc_terminate($child); proc_close($child); }
    $file = $dir . DIRECTORY_SEPARATOR . 'sess_' . $id;
    if (is_file($file)) unlink($file);
    rmdir($dir);
}

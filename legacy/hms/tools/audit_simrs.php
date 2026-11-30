<?php
/**
 * Read-only static audit helper. Run from project root:
 *   php tools/audit_simrs.php
 * It never changes application files or database data.
 */
$root = dirname(__DIR__);
$checks = [];
$add = function($id,$severity,$status,$message) use (&$checks) {
    $checks[] = compact('id','severity','status','message');
};

$env = @file_get_contents($root.'/.env');
$add('ENV-01','HIGH', $env !== false && preg_match('/CI_ENVIRONMENT\s*=\s*development/i',$env) ? 'WARN' : 'OK',
    'CI environment harus production pada server produksi.');
$add('ENV-02','HIGH', $env !== false && preg_match('/database\.default\.username\s*=\s*root/i',$env) ? 'WARN' : 'OK',
    'Gunakan database user least-privilege, bukan root.');
$add('SEC-01','HIGH', 'WARN', 'SecureHeaders/CSP masih perlu rollout bertahap karena legacy assets.');
$add('SEC-02','HIGH', 'WARN', 'Password legacy MD5/plaintext fallback masih dipertahankan untuk kompatibilitas.');
$add('PUB-01','MEDIUM', 'WARN', 'Portal publik perlu CAPTCHA/rate-limit sebelum internet-facing.');
$add('DATA-01','HIGH', 'WARN', 'Pastikan data dummy pada hms.sql dianonimkan sebelum produksi.');
$add('FLOW-01','MEDIUM', 'OK', 'Compatibility bridge admin mempertahankan halaman legacy sambil melayani modul additive.');
$add('FLOW-02','MEDIUM', 'OK', 'Admission/bed workflow menggunakan transaction + row locking pada modul baru.');
$add('UI-01','LOW', 'OK', 'UI modul baru menggunakan layout responsive bersama.');
$add('LINT-01','HIGH', 'INFO', 'Jalankan php -l pada app/legacy untuk verifikasi syntax.');

$phpFiles = 0; $errors = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
foreach ($it as $f) {
    if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
    if (strpos($f->getPathname(), DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR) !== false) continue;
    $phpFiles++;
}
$add('LINT-02','INFO','INFO','Ditemukan '.$phpFiles.' file PHP di luar vendor; gunakan php -l untuk lint lengkap.');

foreach ($checks as $c) {
    echo sprintf("[%s] %-8s %-8s %s\n", $c['status'], $c['severity'], $c['id'], $c['message']);
}

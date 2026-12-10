<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Core/Autoload.php';

use App\Core\Database;
use App\Core\Env;

$rootDir = dirname(__DIR__);
$envPath = $rootDir . '/.env';
$failures = 0;

$check = static function (string $label, bool $ok, string $detail = '') use (&$failures): void {
    $tag = $ok ? 'OK' : 'FAIL';
    echo sprintf("[%s] %s%s\n", $tag, $label, $detail !== '' ? " - {$detail}" : '');
    if (!$ok) {
        $failures++;
    }
};

// 1. PHP Version
$check('PHP >= 8.2.0', PHP_VERSION_ID >= 80200, PHP_VERSION);

// 2. Required extensions
foreach (['pdo_mysql', 'curl', 'openssl', 'mbstring', 'json', 'zlib'] as $ext) {
    $check("Extension: {$ext}", extension_loaded($ext));
}

// 3. .env file & secrets
$hasEnvFile = is_file($envPath);
$check('.env file exists', $hasEnvFile, $envPath);
if ($hasEnvFile) {
    Env::load($envPath);
}

$encKey = Env::getFirst(['APP_ENCRYPTION_KEY', 'ENCRYPTION_KEY']);
$encDecoded = $encKey !== null ? base64_decode($encKey, true) : false;
$check('Encryption key (32 bytes base64)', $encDecoded !== false && strlen($encDecoded) === 32);

$jwtSecret = Env::getFirst(['APP_JWT_SECRET', 'JWT_SECRET']);
$check('JWT secret (>= 32 chars)', $jwtSecret !== null && strlen($jwtSecret) >= 32);

$ipSalt = Env::get('IP_HASH_SALT');
$check('IP_HASH_SALT (>= 8 chars)', $ipSalt !== null && strlen($ipSalt) >= 8);

$hasDbConfig = (Env::get('DATABASE_URL') !== null && Env::get('DATABASE_URL') !== '')
    || (Env::get('DB_HOST') !== null && Env::getFirst(['DB_NAME', 'DB_DATABASE']) !== null);
$check('Database config present', $hasDbConfig);

// 4. Storage directories
foreach (['storage/logs', 'storage/cache'] as $relDir) {
    $dir = $rootDir . '/' . $relDir;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $check("Writable dir: {$relDir}", is_dir($dir) && is_writable($dir));
}

// 5. MySQL connectivity
if ($hasDbConfig && extension_loaded('pdo_mysql')) {
    try {
        $ok = Database::getInstance()->ping();
        $check('MySQL connection', $ok);
    } catch (Throwable $e) {
        $check('MySQL connection', false, $e->getMessage());
    }
}

exit($failures === 0 ? 0 : 1);

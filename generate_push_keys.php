<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$autoload = __DIR__ . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Dépendances absentes. Exécutez d'abord composer install.\n");
    exit(1);
}

if (PHP_OS_FAMILY === 'Windows' && getenv('OPENSSL_CONF') === false) {
    fwrite(STDERR, "Définissez OPENSSL_CONF vers le fichier openssl.cnf de XAMPP avant de lancer ce script.\n");
    exit(1);
}

require $autoload;

$keys = \Minishlink\WebPush\VAPID::createVapidKeys();
$configuration = [
    'publicKey' => $keys['publicKey'],
    'privateKey' => $keys['privateKey'],
    'subject' => 'https://localhost',
];

echo "<?php\n\nreturn " . var_export($configuration, true) . ";\n";

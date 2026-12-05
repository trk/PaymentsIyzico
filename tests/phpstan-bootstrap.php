<?php // __(file-not-translatable)

declare(strict_types=1);

$paymentsPhpstanBootstrap = dirname(__DIR__, 2) . '/Payments/tests/phpstan-bootstrap.php';
if (is_file($paymentsPhpstanBootstrap)) {
	require_once $paymentsPhpstanBootstrap;
}

if (isset($classLoader) && $classLoader instanceof \ProcessWire\WireClassLoader) {
	$classLoader->addNamespace('Totoglu\\PaymentsIyzico', dirname(__DIR__) . '/src/');
}

$iyzicoModuleFile = dirname(__DIR__) . '/PaymentsIyzico.module.php';
if (is_file($iyzicoModuleFile) && !class_exists(\ProcessWire\PaymentsIyzico::class, false)) {
	require_once $iyzicoModuleFile;
}

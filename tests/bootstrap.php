<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

$projectRoot = dirname(__DIR__, 4);
if (is_file($projectRoot . '/vendor/autoload.php')) {
	require_once $projectRoot . '/vendor/autoload.php';
}

$bootstrapPw = ProcessWire::getCurrentInstance();
if ($bootstrapPw instanceof ProcessWire) {
	$loader = $bootstrapPw->classLoader;
	$loader->addNamespace('Totoglu\\PaymentsIyzico', dirname(__DIR__) . '/src/');

	$moduleRoot = dirname(__DIR__, 2);
	$depMap = [
		'Totoglu\\Inertia' => $moduleRoot . '/Inertia/src/',
		'Totoglu\\React' => $moduleRoot . '/React/src/',
		'Totoglu\\Entries' => $moduleRoot . '/Entries/src/',
		'Totoglu\\Contacts' => $moduleRoot . '/Contacts/src/',
		'Totoglu\\Currency' => $moduleRoot . '/Currency/src/',
		'Totoglu\\Payments' => $moduleRoot . '/Payments/src/',
	];
	foreach ($depMap as $ns => $dir) {
		if (is_dir($dir)) {
			$loader->addNamespace($ns, $dir);
		}
	}

	foreach ([
		$moduleRoot . '/Inertia/Inertia.module.php',
		$moduleRoot . '/React/React.module.php',
		$moduleRoot . '/Entries/EntriesField.php',
		$moduleRoot . '/Entries/Entries.module.php',
		$moduleRoot . '/Contacts/Contacts.module.php',
		$moduleRoot . '/Currency/Currency.module.php',
		$moduleRoot . '/Payments/Payments.module.php',
		$moduleRoot . '/Payments/ProcessPayments.module.php',
		dirname(__DIR__) . '/PaymentsIyzico.module.php',
	] as $modFile) {
		if (is_file($modFile)) {
			require_once $modFile;
		}
	}
}

/**
 * Boot Payments and PaymentsIyzico for Pest feature tests.
 *
 * @return array{payments: Payments, driverModule: PaymentsIyzico}
 */
function bootPaymentsIyzicoForTesting(): array
{
	$pw = ProcessWire::getCurrentInstance();
	if (!$pw instanceof ProcessWire) {
		throw new \RuntimeException('ProcessWire instance is not booted.');
	}

	$modules = $pw->modules;
	foreach (['Inertia', 'React', 'Entries', 'Contacts', 'Currency', 'Payments'] as $dep) {
		if (!$modules->isInstalled($dep)) {
			$modules->install($dep);
		}
		$modules->get($dep);
	}

	$payments = $modules->get('Payments');
	if (!$payments instanceof Payments) {
		throw new \RuntimeException('Payments module failed to load.');
	}

	$payments->init();
	$payments->tables()->ensureTables();

	$entries = $modules->get('Entries');
	if ($entries instanceof Entries) {
		\Totoglu\Payments\Storage\PaymentsBlueprints::register($entries, true);
		\Totoglu\Payments\Storage\PaymentsBlueprints::seedDefaults($entries);
	}

	if (!$modules->isInstalled('PaymentsIyzico')) {
		$modules->install('PaymentsIyzico');
	}
	$driverModule = $modules->get('PaymentsIyzico');
	if (!$driverModule instanceof PaymentsIyzico) {
		throw new \RuntimeException('PaymentsIyzico module failed to load.');
	}

	$driverModule->init();
	$payments->drivers()->reset();

	return [
		'payments' => $payments,
		'driverModule' => $driverModule,
	];
}

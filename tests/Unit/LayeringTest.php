<?php // __(file-not-translatable)

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

describe('PaymentsIyzico architecture and layering invariants', function (): void {
	it('contains zero prohibited third-party brand analogies across code and docs', function (): void {
		$root = dirname(__DIR__, 2);
		$forbidden = [
			'YOOtheme', 'SEOmatic', 'Retour', 'Verbb', 'Formie', 'Directus', 'Statamic',
			'Filament', 'WordPress', 'Laravel', 'Eloquent', 'Artisan', 'Lucide', 'Tabler',
			'shadcn', 'Figma', 'Iconify', 'Stripe', 'Paddle', 'PayPal', 'Braintree',
			'Adyen', 'Klarna', 'Mollie', 'Craft', 'Shopify', 'TODO', 'FIXME', 'TBD',
		];

		$iter = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
		);

		$violations = [];
		foreach ($iter as $file) {
			if (!$file instanceof SplFileInfo || !$file->isFile()) {
				continue;
			}
			$path = str_replace('\\', '/', $file->getPathname());
			if (
				str_contains($path, '/node_modules/')
				|| str_contains($path, '/vendor/')
				|| str_contains($path, '/tests/Unit/LayeringTest.php')
			) {
				continue;
			}
			$ext = strtolower($file->getExtension());
			if (!in_array($ext, ['php', 'md', 'json', 'neon'], true)) {
				continue;
			}
			$content = file_get_contents($path);
			if (!is_string($content)) {
				continue;
			}
			foreach ($forbidden as $term) {
				if (preg_match('/\b' . preg_quote($term, '/') . '\b/i', $content) === 1) {
					$violations[] = basename($path) . ':' . $term;
				}
			}
		}

		expect($violations)->toBe([]);
	});

	it('prevents sibling module leakage outside Payments driver scope', function (): void {
		$root = dirname(__DIR__, 2);
		$multiWordSiblings = [
			'PaymentsStripe', 'PaymentsPaddle',
			'ProcessCommerce', 'ProcessCharter', 'ProcessTour', 'ProcessCampaign',
			'ProcessAccount', 'ProcessHeadless', 'ProcessBlocks', 'ProcessForms',
			'ProcessNavigation', 'ProcessSeo', 'ProcessAi', 'ProcessContacts',
			'ProcessCurrency', 'ProcessPackages', 'ProcessEntries',
		];
		$singleWordSiblings = [
			'Commerce', 'Charter', 'Tour', 'Campaign', 'Account', 'Headless',
			'Blocks', 'Forms', 'Navigation', 'Seo', 'Ai', 'Contacts',
			'Packages', 'Entries', 'React', 'Inertia',
		];

		$iter = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
		);

		$leaks = [];
		foreach ($iter as $file) {
			if (!$file instanceof SplFileInfo || !$file->isFile()) {
				continue;
			}
			$path = str_replace('\\', '/', $file->getPathname());
			if (
				str_contains($path, '/vendor/')
				|| str_contains($path, '/node_modules/')
				|| str_contains($path, '/tests/')
				|| strtolower($file->getExtension()) !== 'php'
			) {
				continue;
			}
			$content = (string) file_get_contents($path);
			foreach ($multiWordSiblings as $mod) {
				if (preg_match('/\b' . preg_quote($mod, '/') . '\b/', $content) === 1) {
					$leaks[] = $path . ' -> ' . $mod;
				}
			}
			foreach ($singleWordSiblings as $mod) {
				$quoted = preg_quote($mod, '/');
				$structuralPattern = '/(?:'
					. 'Totoglu\\\\{1,2}' . $quoted . '\b'
					. '|ProcessWire\\\\' . $quoted . '\b'
					. '|\b(?:new|extends|implements|instanceof)\s+' . $quoted . '\b'
					. '|\b' . $quoted . '::'
					. '|->(?:get|getModule|isInstalled|getModuleInfo|getModuleInfoVerbose|getConfig|getModuleID)\(\s*[\'"]' . $quoted . '[\'"]'
					. '|\b' . $quoted . '\.module\.php'
					. '|\/' . $quoted . '\/'
					. ')/';
				if (preg_match($structuralPattern, $content) === 1) {
					$leaks[] = $path . ' -> ' . $mod;
				}
			}
		}

		expect($leaks)->toBe([]);
	});

	it('enforces canonical composer manifest and zero legacy route/package tokens', function (): void {
		$root = dirname(__DIR__, 2);
		/** @var array{name?: string, require?: array<string, string>} $composer */
		$composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 16, JSON_THROW_ON_ERROR);

		expect($composer['name'] ?? '')->toBe('trk/processwire-payments-iyzico')
			->and($composer['require'] ?? [])->toHaveKey('trk/processwire-payments');

		$targets = [
			$root . '/PaymentsIyzico.module.php',
			$root . '/composer.json',
			$root . '/README.md',
			$root . '/API.md',
			$root . '/AGENTS.md',
		];
		foreach (['src', 'docs'] as $subDir) {
			$dirPath = $root . '/' . $subDir;
			if (!is_dir($dirPath)) {
				continue;
			}
			$iter = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($dirPath, FilesystemIterator::SKIP_DOTS)
			);
			foreach ($iter as $file) {
				if ($file instanceof SplFileInfo && $file->isFile() && in_array(strtolower($file->getExtension()), ['php', 'md'], true)) {
					$targets[] = $file->getPathname();
				}
			}
		}

		$hits = [];
		foreach ($targets as $target) {
			if (!is_file($target)) {
				continue;
			}
			$content = (string) file_get_contents($target);
			if (preg_match('/\/_wp\/|\/_wc\/|\/_commerce\/|\/_charter\/|processpayments|for\s+ProcessPayments/i', $content, $m) === 1) {
				$hits[] = basename($target) . ':' . $m[0];
			}
		}

		expect($hits)->toBe([]);
	});

	it('keeps PaymentsIyzico.info.php pure, lazy, and flagged as paymentsDriver', function (): void {
		$infoPath = dirname(__DIR__, 2) . '/PaymentsIyzico.info.php';
		expect(is_file($infoPath))->toBeTrue();
		$src = (string) file_get_contents($infoPath);
		expect(str_contains($src, 'Totoglu'))->toBeFalse();
		expect(str_contains($src, '::'))->toBeFalse();

		$info = require $infoPath;
		expect($info['autoload'])->toBeFalse()
			->and($info['singular'])->toBeTrue()
			->and($info['paymentsDriver'])->toBeTrue()
			->and($info['requires'])->toContain('Payments');
	});

	it('marks all test PHP files non-translatable on line 1', function (): void {
		$testRoot = dirname(__DIR__);
		$iter = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($testRoot, FilesystemIterator::SKIP_DOTS)
		);

		$badFiles = [];
		foreach ($iter as $file) {
			if (!$file instanceof SplFileInfo || !$file->isFile() || strtolower($file->getExtension()) !== 'php') {
				continue;
			}
			$handle = fopen($file->getPathname(), 'r');
			$firstLine = $handle !== false ? trim((string) fgets($handle)) : '';
			if ($handle !== false) {
				fclose($handle);
			}
			if ($firstLine !== '<?php // __(file-not-translatable)') {
				$badFiles[] = $file->getFilename();
			}
		}

		expect($badFiles)->toBe([]);
	});
});

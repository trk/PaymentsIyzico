<?php

declare(strict_types=1);

namespace ProcessWire;

return [
	'title' => 'Payments — iyzico Driver',
	'version' => 12,
	'summary' => 'iyzico REST v2 payment gateway driver for Payments supporting direct card, 3DS, hosted checkout form, installments, card storage, subscriptions, and X-IYZ-SIGNATURE-V3 webhooks.',
	'href' => 'https://github.com/trk/PaymentsIyzico',
	'author' => 'İskender Totoğlu',
	'icon' => 'credit-card',
	'autoload' => false,
	'singular' => true,
	'permanent' => false,
	'paymentsDriver' => true,
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.271',
		'Payments',
	],
];

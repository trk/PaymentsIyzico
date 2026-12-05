<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Payments\Service\DriverRegistry;
use Totoglu\PaymentsIyzico\IyzicoGateway;

class PaymentsIyzico extends WireData implements Module
{
	private bool $driverHookRegistered = false;

	private ?IyzicoGateway $gatewayInstance = null;

	public function __construct()
	{
		parent::__construct();
		if ($this->wire() !== null) {
			$this->registerNamespaces();
		}
	}

	public function wired(): void
	{
		parent::wired();
		$this->registerNamespaces();
	}

	public function init(): void
	{
		$this->registerNamespaces();

		if ($this->driverHookRegistered) {
			return;
		}
		$this->driverHookRegistered = true;

		$this->addHookAfter('Payments::registerDrivers', function (HookEvent $event): void {
			$registry = $event->arguments(0);
			if ($registry instanceof DriverRegistry) {
				$registry->registerDriver($this->gateway());
			}
		});
	}

	public function gateway(): IyzicoGateway
	{
		if ($this->gatewayInstance === null) {
			$this->registerNamespaces();
			$gateway = new IyzicoGateway();
			$this->wire($gateway);
			$this->gatewayInstance = $gateway;
		}

		return $this->gatewayInstance;
	}

	private function registerNamespaces(): void
	{
		$this->wire()->classLoader->addNamespace('Totoglu\\PaymentsIyzico', __DIR__ . '/src/');
	}
}

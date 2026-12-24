<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

/**
 * The receiver the checks of a manifest report their faults to. The first-only one throws the first fault, as the
 * catalog reads a manifest; the all one keeps every fault and lets the check go on.
 */
final class ManifestFaults
{
	/** @var list<ManifestException> */
	private array $faults = [];

	private function __construct(private readonly bool $collectsAll)
	{
	}

	public static function firstOnly(): self
	{
		return new self(false);
	}

	public static function all(): self
	{
		return new self(true);
	}

	/**
	 * @throws ManifestException the fault itself, when only the first one is wanted
	 */
	public function add(string $nodePath, string $reason): void
	{
		$fault = new ManifestException($nodePath, $reason);
		if (!$this->collectsAll)
		{
			throw $fault;
		}

		$this->faults[] = $fault;
	}

	public function isEmpty(): bool
	{
		return $this->faults === [];
	}

	/**
	 * @return list<ManifestException> in the order they were found
	 */
	public function faults(): array
	{
		return $this->faults;
	}
}

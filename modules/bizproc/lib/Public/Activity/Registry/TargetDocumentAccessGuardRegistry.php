<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Registry;

use Bitrix\Bizproc\Internal\Service\IntegrationClassLocator;
use Bitrix\Bizproc\Public\Activity\Interface\TargetDocumentAccessGuard;

final class TargetDocumentAccessGuardRegistry
{
	/** @var array<string, TargetDocumentAccessGuard|null> */
	private array $guardsByModule = [];

	public function __construct(private readonly IntegrationClassLocator $locator = new IntegrationClassLocator())
	{
	}

	public function register(string $documentModule, TargetDocumentAccessGuard $guard): void
	{
		$this->guardsByModule[mb_strtolower($documentModule)] = $guard;
	}

	public function resolve(\CBPActivity $activity): ?TargetDocumentAccessGuard
	{
		$rootDocumentId = $activity->getRootActivity()->getDocumentId();
		$module = mb_strtolower((string)(is_array($rootDocumentId) ? ($rootDocumentId[0] ?? '') : ''));
		if ($module === '')
		{
			return null;
		}

		if (!array_key_exists($module, $this->guardsByModule))
		{
			$this->guardsByModule[$module] = $this->loadGuard($module);
		}

		return $this->guardsByModule[$module];
	}

	private function loadGuard(string $module): ?TargetDocumentAccessGuard
	{
		$guard = $this->locator->locate(
			$module,
			'NodeFilter\\TargetDocumentAccessGuard',
			TargetDocumentAccessGuard::class,
		);

		return $guard instanceof TargetDocumentAccessGuard ? $guard : null;
	}
}

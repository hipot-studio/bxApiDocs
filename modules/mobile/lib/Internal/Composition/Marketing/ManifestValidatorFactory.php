<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Composition\Marketing;

use Bitrix\Mobile\Internal\Service\Marketing\Manifest\ManifestValidator;
use Bitrix\Mobile\Internal\Service\Marketing\Registry;
use Bitrix\Mobile\Internal\Service\Marketing\SelectionLog;
use Psr\Container\ContainerInterface;

/**
 * Puts the validator of the manifests of the banners together with the default composition: every call of the
 * validator checks against a new registry of createDefault(), its onboarding part included, and the lines its
 * journal would write are dropped, since the validator only reads.
 */
final class ManifestValidatorFactory
{
	public function __construct(private readonly ?ContainerInterface $services = null)
	{
	}

	public function create(): ManifestValidator
	{
		$services = $this->services;
		$registryProvider = static function () use ($services): Registry {
			$dropped = new SelectionLog(static function (string $line): void {});

			return (new DefaultRegistryFactory($services))->createDefault($dropped);
		};

		return new ManifestValidator($registryProvider);
	}
}

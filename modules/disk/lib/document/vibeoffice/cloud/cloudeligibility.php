<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Cloud;

use Bitrix\Disk\Configuration;
use Bitrix\Disk\Document\Vibeoffice;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Service\Environment;
use Bitrix\Main\DI\ServiceLocator;

final class CloudEligibility
{
	private readonly Environment $environment;
	private readonly Vibeoffice\Configuration $configuration;

	public function __construct(?Environment $environment = null, ?Vibeoffice\Configuration $configuration = null)
	{
		$this->environment = $environment ?? ServiceLocator::getInstance()->get(Environment::class);
		$this->configuration = $configuration ?? new Vibeoffice\Configuration();
	}

	public function isLocallyEligible(array $journal): bool
	{
		return ($journal['state'] ?? null) !== 'disabled'
			&& $this->zoneAllowed()
			&& $this->r7Available()
			&& !$this->hasForeignCredentials($journal)
		;
	}

	// An eligible portal is registered when it is asked for, not merely because it may be: the R7 editor is
	// its default, someone opened a document in VibeOffice on it (a user who chose the R7 editor for themselves
	// gets there on a portal with another default), or its registration has already begun.
	public function isRequested(array $journal): bool
	{
		return ($journal['openRequestedAt'] ?? null) !== null
			|| in_array($journal['state'] ?? null, ['applying', 'registered', 'done'], true)
			|| Configuration::getDefaultViewerServiceCode(false) === 'onlyoffice'
		;
	}

	public function zoneAllowed(): bool
	{
		return in_array($this->environment->getPortalZone(), ['ru', 'by'], true);
	}

	// The portal viewer is not required: a user who chose the R7 editor for themselves opens documents
	// in VibeOffice on a portal with another viewer too.
	public function r7Available(): bool
	{
		return Configuration::isEnabledDocuments()
			&& !Configuration::isCustomServerSaved()
			&& !Driver::getInstance()->getDocumentHandlersManager()->isClientServerSelected()
		;
	}

	public function hasForeignCredentials(array $journal): bool
	{
		if ($this->configuration->hasLocalCredentialOverride()
			|| $this->configuration->hasSiteCredentialOverride()
			|| $this->configuration->getManagedState() !== null)
		{
			return true;
		}

		$credentials = [
			$this->configuration->getServer(),
			$this->configuration->getKeyId(),
			$this->configuration->getApiSecret(),
			$this->configuration->getWebhookSecret(),
		];
		$present = array_filter($credentials, static fn(?string $value): bool => $value !== null && $value !== '');
		if ($present === [])
		{
			return false;
		}

		$owned = count($present) === 4
			&& in_array($journal['state'] ?? null, ['applying', 'registered', 'done'], true)
			&& ($journal['keyId'] ?? null) === $credentials[1]
		;

		return !$owned;
	}
}

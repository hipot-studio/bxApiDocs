<?php

namespace Bitrix\Sign\Service\Placeholder\Restriction;

use Bitrix\Sign\Item;
use Bitrix\Sign\Type\BlockParty;
use Bitrix\Sign\Type\Document\SchemeType;
use Bitrix\Sign\Type\DocumentScenario;
use Bitrix\Sign\Type\Member\Role;

class ScenarioContextFactory
{
	public function __construct(
		private readonly ?RequiredFieldRegistrationCache $requiredFieldRegistrationCache = null,
		private readonly ?RequiredFieldDescriptorResolver $requiredFieldDescriptorResolver = null,
	)
	{
	}

	public function fromDocument(Item\Document $document): ScenarioContext
	{
		$isMassDocument = $this->resolveMassDocument($document);

		return new ScenarioContext(
			scenario: $document->scenario,
			initiatedByType: $document->initiatedByType,
			isMassDocument: $isMassDocument,
			externalIdSourceType: $document->externalIdSourceType,
			externalDateCreateSourceType: $document->externalDateCreateSourceType,
			region: ScenarioContext::resolveRegion(),
			providerCode: $document->providerCode,
			hcmLinkCompanyId: $document->hcmLinkCompanyId,
			registeredSignerFieldNames: $isMassDocument === true
				? $this->resolveRegisteredNames($document) : null,
		);
	}

	private function resolveRegisteredNames(Item\Document $document): ?array
	{
		if ($document->id === null)
		{
			return null;
		}
		try
		{
			$metadata = ($this->requiredFieldRegistrationCache ?? new RequiredFieldRegistrationCache())->read($document);
			if ($metadata === null)
			{
				return null;
			}
			$resolver = $this->requiredFieldDescriptorResolver ?? new RequiredFieldDescriptorResolver();
			$names = [];
			foreach ($metadata as $requiredField)
			{
				if ($requiredField->role !== Role::SIGNER)
				{
					continue;
				}
				$selection = $resolver->resolve($document, $requiredField, BlockParty::LAST_PARTY);
				if ($selection['state'] === 'known_absent')
				{
					continue;
				}
				if ($selection['state'] !== 'descriptor' || !is_string($selection['descriptor']['fieldName'] ?? null))
				{
					return null;
				}
				$names[] = $selection['descriptor']['fieldName'];
			}

			return $names;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function resolveMassDocument(Item\Document $document): ?bool
	{
		if (!DocumentScenario::isB2EScenario($document->scenario))
		{
			return false;
		}

		return match ($document->scheme)
		{
			SchemeType::DEFAULT => false,
			SchemeType::ORDER => true,
			default => null,
		};
	}
}

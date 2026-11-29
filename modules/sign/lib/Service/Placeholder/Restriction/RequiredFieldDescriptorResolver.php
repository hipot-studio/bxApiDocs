<?php

namespace Bitrix\Sign\Service\Placeholder\Restriction;

use Bitrix\Sign\Factory\Field;
use Bitrix\Sign\Helper\Field\NameHelper;
use Bitrix\Sign\Helper\Field\UserFieldCodeHelper;
use Bitrix\Sign\Item;
use Bitrix\Sign\Repository\BlankRepository;
use Bitrix\Sign\Repository\BlockRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Document\FieldService;
use Bitrix\Sign\Service\Integration\HumanResources\HcmLinkFieldService;
use Bitrix\Sign\Service\Providers\LegalInfoProvider;
use Bitrix\Sign\Service\Providers\ProfileProvider;
use Bitrix\Sign\Type\BlockCode;
use Bitrix\Sign\Type\DocumentScenario;
use Bitrix\Sign\Type\FieldType;
use Bitrix\Sign\Type\Member\Role;

class RequiredFieldDescriptorResolver
{
	private readonly HcmLinkFieldService $hcmLinkFieldService;
	private readonly LegalInfoProvider $legalInfoProvider;
	private readonly BlockRepository $blockRepository;
	private readonly BlankRepository $blankRepository;
	private readonly PlaceholderRestrictionService $placeholderRestrictionService;
	private readonly FieldService $fieldService;
	private readonly ProfileProvider $profileProvider;
	private array $regionalBlockCodesByBlankId = [];

	public function __construct(
		?HcmLinkFieldService $hcmLinkFieldService = null,
		?LegalInfoProvider $legalInfoProvider = null,
		?BlockRepository $blockRepository = null,
		?BlankRepository $blankRepository = null,
		?PlaceholderRestrictionService $placeholderRestrictionService = null,
		?FieldService $fieldService = null,
		?ProfileProvider $profileProvider = null,
	)
	{
		$container = Container::instance();
		$this->hcmLinkFieldService = $hcmLinkFieldService ?? $container->getHcmLinkFieldService();
		$this->legalInfoProvider = $legalInfoProvider ?? $container->getLegalInfoProvider();
		$this->blockRepository = $blockRepository ?? $container->getBlockRepository();
		$this->blankRepository = $blankRepository ?? $container->getBlankRepository();
		$this->placeholderRestrictionService = $placeholderRestrictionService ?? $container->getPlaceholderRestrictionService();
		$this->fieldService = $fieldService ?? $container->getDocumentFieldService();
		$this->profileProvider = $profileProvider ?? $container->getServiceProfileProvider();
	}

	public function resolve(Item\Document $document, Item\B2e\RequiredField $requiredField, int $party): array
	{
		if (!DocumentScenario::isB2EScenario($document->scenario))
		{
			return $this->withoutDescriptor('known_absent');
		}
		$blank = $document->blankId === null ? null : $this->blankRepository->getById($document->blankId);
		if ($blank === null)
		{
			return $this->withoutDescriptor('unknown');
		}
		if (!$blank->hasPlaceholders)
		{
			return $this->withoutDescriptor('known_absent');
		}
		$selection = $this->resolveBlock($document, $requiredField, $party);
		if ($selection === null)
		{
			return $this->withoutDescriptor('known_absent');
		}
		['blockCode' => $code, 'sourceName' => $sourceName] = $selection;
		if ($code === BlockCode::B2E_HCMLINK_REFERENCE)
		{
			$parsed = $this->hcmLinkFieldService->parseName($sourceName);
			if ($parsed === null || $parsed->integrationId !== $document->hcmLinkCompanyId || $parsed->id <= 0)
			{
				return $this->withoutDescriptor('unknown');
			}
			$type = $this->hcmLinkFieldService->getFieldTypeByName($sourceName);
		}
		elseif (FieldType::isRegional($requiredField->type))
		{
			$type = $requiredField->type;
		}
		else
		{
			if ($requiredField->role === Role::ASSIGNEE && $document->representativeId === null)
			{
				return $this->withoutDescriptor('known_absent');
			}
			$profileName = UserFieldCodeHelper::removePrefix($sourceName);
			if ($profileName !== LegalInfoProvider::VIRTUAL_FULL_NAME_FIELD && !$this->profileProvider->isProfileField($profileName))
			{
				return $this->withoutDescriptor('unknown');
			}
			$description = $this->profileProvider->getDescriptionByFieldName($profileName);
			$rawType = (string)($description['type'] ?? '');
			if ($this->placeholderRestrictionService->isFieldTypeUnsupported($rawType, $requiredField->role,
				ScenarioContext::fromAxes(initiatedByType: $document->initiatedByType)))
			{
				return $this->withoutDescriptor('known_absent');
			}
			$type = $this->fieldService->resolveProfileFieldType($profileName, $rawType);
		}
		$name = Field::getRequiredFieldName($code, $type, $party, $sourceName);
		if (!NameHelper::isValidFieldName($name))
		{
			return $this->withoutDescriptor('unknown');
		}

		return ['state' => 'descriptor', 'descriptor' => [
			'blockCode' => $code, 'sourceName' => $sourceName, 'fieldType' => $type,
			'fieldName' => $name, 'party' => $party, 'role' => $requiredField->role,
		]];
	}

	public function resolveBlock(Item\Document $document, Item\B2e\RequiredField $requiredField, int $party): ?array
	{
		$name = null;
		$code = null;
		if ($document->hcmLinkCompanyId && $this->hcmLinkFieldService->isAvailable())
		{
			$name = $this->hcmLinkFieldService->getHcmRequiredFieldSelectorNameByType(
				$document->hcmLinkCompanyId, $requiredField->type, $party,
			);
			$code = BlockCode::B2E_HCMLINK_REFERENCE;
		}
		if (!$name)
		{
			$name = $this->legalInfoProvider->getFirstFieldNameByType($requiredField->type);
			$code = BlockCode::getB2eReferenceCodeByRole($requiredField->role);
		}
		if (FieldType::isRegional($requiredField->type))
		{
			if ($this->shouldCreateRegionalBlock($document, $code, $requiredField->type))
			{
				$code = $this->regionalBlockCode($requiredField->type);
				$name = NameHelper::create($code, $requiredField->type, $party);
			}
			elseif ($code !== BlockCode::B2E_HCMLINK_REFERENCE)
			{
				return null;
			}
		}

		return $name ? ['blockCode' => $code, 'sourceName' => $name] : null;
	}

	public function shouldCreateRegionalBlock(Item\Document $document, ?string $currentCode, string $fieldType): bool
	{
		return $this->placeholderRestrictionService->isRegionalBlockRequired(
			ScenarioContext::fromAxes(initiatedByType: $document->initiatedByType),
			fn(): bool => $currentCode !== BlockCode::B2E_HCMLINK_REFERENCE
				&& $document->blankId !== null
				&& in_array($this->regionalBlockCode($fieldType),
					($this->regionalBlockCodesByBlankId[$document->blankId] ??= $this->blockRepository
						->getExistingB2eRegionalBlockCodesByBlankId($document->blankId)), true),
		);
	}

	private function regionalBlockCode(string $type): ?string
	{
		return match ($type)
		{
			FieldType::EXTERNAL_ID => BlockCode::B2E_EXTERNAL_ID,
			FieldType::EXTERNAL_DATE => BlockCode::B2E_EXTERNAL_DATE_CREATE,
			default => null,
		};
	}

	private function withoutDescriptor(string $state): array
	{
		return ['state' => $state, 'descriptor' => null];
	}
}

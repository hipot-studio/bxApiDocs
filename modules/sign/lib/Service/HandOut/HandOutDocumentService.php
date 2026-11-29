<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main\Type\DateTime;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\HandOut\Source;
use Bitrix\Sign\Item\HandOut\TemplateFilling;
use Bitrix\Sign\Repository\HandOut\SourceRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\BlockCode;
use Bitrix\Sign\Type\Document\CreationSourceType;
use Bitrix\Sign\Type\Document\ExternalDateCreateSourceType;
use Bitrix\Sign\Type\Document\ExternalIdSourceType;
use Bitrix\Sign\Type\Member\EntityType;
use Bitrix\Sign\Type\Member\Role;

/**
 * A hand-out document is a service one: it carries a filled copy to its recipients and is never
 * signed. The trait that tells it apart is the source it was created from, and this is the only
 * place that reads it - every branch that has to leave such a document alone asks here.
 *
 * Such a document has no company side: no company is sent to the signing service, so it finds no
 * provider, and nobody but the recipients is a member. What the template knows about the company
 * side is still substituted into the copy - the blocks of the company side are filled through the
 * member of each recipient, read against the company and the representative of the template.
 * None of it is written on the document: the lists, the safe and the access checks of a company and
 * of a representative read those columns, and the copies of the recipients would show up there.
 */
class HandOutDocumentService
{
	/**
	 * Blocks of the company side that carry no value of the company to substitute: a copy handed out
	 * is never signed, and a 1C field needs the employee matched in the HCM link of the document.
	 */
	private const COMPANY_SIDE_BLOCKS_WITHOUT_VALUE = [
		BlockCode::MY_SIGN,
		BlockCode::MY_STAMP,
		BlockCode::B2E_HCMLINK_REFERENCE,
	];

	/**
	 * The nearest holder of a structure role by role and employee. Every template of an operation has a
	 * service document of its own filled for the same recipients, and the structure answers one employee
	 * per lookup: without this a recipient is looked up once per template and portion. Kept for the
	 * process only - one pass of the queue agent or one request.
	 *
	 * @var array<string, int>
	 */
	private array $nearestUserIdsByRole = [];

	public function __construct(
		private readonly ?SourceRepository $sourceRepository = null,
	)
	{
	}

	public function isHandOutDocument(?Item\Document $document): bool
	{
		return $document?->creationSourceType === CreationSourceType::HAND_OUT;
	}

	/**
	 * A template keeps either a user or a structure role as its representative, and a role stands for
	 * a different person for every employee - the nearest holder of the role above them, the way the
	 * sending by a template resolves it.
	 *
	 * @param list<int> $recipientUserIds
	 * @param bool $firstRepresentativeOnly stop at the first represented recipient - enough to name the
	 *                                      fields of the representative, which are alike for everyone
	 *
	 * @return TemplateFilling|null null for a document that is no hand-out one or lost its template
	 */
	public function findTemplateFilling(
		Item\Document $document,
		array $recipientUserIds,
		bool $firstRepresentativeOnly = false,
	): ?TemplateFilling
	{
		if (!$this->isHandOutDocument($document) || (int)$document->createdFromDocumentId < 1)
		{
			return null;
		}

		$repository = $this->sourceRepository ?? new SourceRepository();
		$source = $repository->findByHandOutAndDocument(
			(int)$document->creationSourceEntityId,
			(int)$document->createdFromDocumentId,
		);
		if ($source !== null && $source->isDocumentSnapshot())
		{
			return $this->restoreSnapshot($document, $source, $recipientUserIds, $firstRepresentativeOnly);
		}
		if ($source !== null && !$source->isTemplateFilling())
		{
			return null;
		}
		if ($document->templateId !== null)
		{
			$matching = array_values(array_filter(
				$repository->listByHandOutId((int)$document->creationSourceEntityId),
				static fn(Source $candidate): bool => $candidate->templateId === $document->templateId,
			));
			if (count($matching) > 1 || (count($matching) === 1 && !$matching[0]->isTemplateFilling()))
			{
				return null;
			}
			$source = $matching[0] ?? null;
		}

		$template = Container::instance()->getDocumentRepository()->getById((int)$document->createdFromDocumentId);
		if ($template === null)
		{
			return null;
		}

		$companySide = Container::instance()
			->getMemberRepository()
			->getByDocumentIdWithRole((int)$template->id, Role::ASSIGNEE)
		;

		$filling = clone $document;
		$filling->companyEntityId = $template->companyEntityId;
		$filling->externalId = $template->externalId;
		$filling->externalIdSourceType = $template->externalIdSourceType;
		$filling->externalDateCreate = $template->externalDateCreate;
		$filling->externalDateCreateSourceType = $template->externalDateCreateSourceType;

		return new TemplateFilling(
			document: $filling,
			companyPresetId: $companySide?->presetId,
			representativeIds: $this->resolveRepresentativeIds(
				$template,
				$companySide,
				$recipientUserIds,
				$firstRepresentativeOnly,
			),
			templateHcmLinkCompanyId: $template->hcmLinkCompanyId,
			documentFields: $this->getDocumentFields($source),
		);
	}

	/**
	 * The document the blocks of one recipient are read against.
	 */
	public function makeRecipientDocument(TemplateFilling $filling, int $recipientUserId): Item\Document
	{
		$document = clone $filling->document;
		$document->representativeId = $filling->representativeIds[$recipientUserId] ?? null;

		return $document;
	}

	/**
	 * The company side as the sending by a template makes it - a member of the company with its
	 * requisites preset - played by the member of a recipient: the fields are named for its party and
	 * reach the service under the member of the recipient.
	 */
	public function makeCompanySideMember(Item\Member $recipient, TemplateFilling $filling): Item\Member
	{
		$companySide = clone $recipient;
		$companySide->id = null;
		$companySide->role = Role::ASSIGNEE;
		$companySide->entityType = EntityType::COMPANY;
		$companySide->entityId = $filling->document->companyEntityId;
		$companySide->presetId = $filling->companyPresetId;

		return $companySide;
	}

	public function isCompanySideBlock(Item\Block $block): bool
	{
		return $block->role === Role::ASSIGNEE
			&& !in_array($block->code, self::COMPANY_SIDE_BLOCKS_WITHOUT_VALUE, true)
		;
	}

	protected function findNearestUserIdByRole(int $employeeUserId, int $roleId): int
	{
		return Container::instance()
			->getHumanResourcesStructureNodeService()
			->getNearestUserIdByEmployeeUserIdAndRoleId($employeeUserId, $roleId)
		;
	}

	/**
	 * @param list<int> $recipientUserIds
	 *
	 * @return array<int, int>
	 */
	private function resolveRepresentativeIds(
		Item\Document $template,
		?Item\Member $companySide,
		array $recipientUserIds,
		bool $firstRepresentativeOnly,
	): array
	{
		$representativeId = (int)$template->representativeId;
		if ($representativeId < 1 || $recipientUserIds === [])
		{
			return [];
		}

		if ($companySide?->entityType !== EntityType::ROLE)
		{
			return $firstRepresentativeOnly
				? [$recipientUserIds[0] => $representativeId]
				: array_fill_keys($recipientUserIds, $representativeId)
			;
		}

		$representatives = [];
		foreach ($recipientUserIds as $recipientUserId)
		{
			$userId = $this->nearestUserIdsByRole["$representativeId:$recipientUserId"]
				??= $this->findNearestUserIdByRole($recipientUserId, $representativeId)
			;
			if ($userId < 1)
			{
				continue;
			}

			$representatives[$recipientUserId] = $userId;
			if ($firstRepresentativeOnly)
			{
				break;
			}
		}

		return $representatives;
	}

	private function getDocumentFields(?Source $source): array
	{
		$filling = $source?->snapshot['filling'] ?? null;

		return is_array($filling) && ($filling['version'] ?? null) === 1
			&& is_array($filling['documentFields'] ?? null)
			? $filling['documentFields']
			: [];
	}

	private function restoreSnapshot(
		Item\Document $document,
		Source $source,
		array $recipientUserIds,
		bool $firstRepresentativeOnly,
	): ?TemplateFilling
	{
		$filling = $source->snapshot['filling'] ?? null;
		if (!is_array($filling) || ($filling['version'] ?? null) !== 1)
		{
			return null;
		}

		$saved = $source->snapshot['document'] ?? [];
		$saved = is_array($saved) ? $saved : [];
		$side = $filling['companySide'] ?? null;
		$companyId = $saved['companyEntityId'] ?? null;
		$hasCompanySide = is_array($side)
			&& array_key_exists('presetId', $side)
			&& array_key_exists('representativeType', $side)
			&& in_array($side['representativeType'], ['user', 'role', null], true)
			&& ($side['presetId'] === null || (is_int($side['presetId']) && $side['presetId'] >= 0))
			&& is_int($companyId) && $companyId > 0;
		$context = clone $document;
		$context->companyEntityId = $hasCompanySide ? $companyId : null;
		$representativeId = $saved['representativeId'] ?? null;
		$context->representativeId = $hasCompanySide
			&& in_array($side['representativeType'], ['user', 'role'], true)
			&& is_int($representativeId) && $representativeId > 0
			? $representativeId
			: null;
		$context->externalId = is_string($saved['externalId'] ?? null) ? $saved['externalId'] : null;
		$context->externalIdSourceType = is_string($saved['externalIdSourceType'] ?? null)
			? ExternalIdSourceType::tryFrom($saved['externalIdSourceType']) : null;
		$context->externalDateCreate = is_int($saved['externalDateCreate'] ?? null)
			? DateTime::createFromTimestamp($saved['externalDateCreate']) : null;
		$context->externalDateCreateSourceType = is_string($saved['externalDateCreateSourceType'] ?? null)
			? ExternalDateCreateSourceType::tryFrom($saved['externalDateCreateSourceType']) : null;
		$companySide = $hasCompanySide ? new Item\Member(
			entityType: $side['representativeType'] === 'role' ? EntityType::ROLE : EntityType::COMPANY,
		) : null;

		return new TemplateFilling(
			document: $context,
			companyPresetId: $hasCompanySide ? $side['presetId'] : null,
			representativeIds: $this->resolveRepresentativeIds(
				$context, $companySide, $recipientUserIds, $firstRepresentativeOnly,
			),
			documentFields: $this->getDocumentFields($source),
			hasCompanySide: $hasCompanySide,
		);
	}
}

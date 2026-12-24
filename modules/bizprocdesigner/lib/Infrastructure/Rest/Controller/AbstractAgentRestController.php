<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Infrastructure\Rest\Controller;

use Bitrix\Bizproc\Workflow\Template\AgentOwnedMetadata;
use Bitrix\BizprocDesigner\Infrastructure\Rest\Controller\ActionFilter\AgentTokenFilter;
use Bitrix\BizprocDesigner\Infrastructure\Rest\Controller\ActionFilter\AiAvailabilityFilter;
use Bitrix\BizprocDesigner\Infrastructure\Rest\Service\UnconvertibleGraphReader;
use Bitrix\BizprocDesigner\Internal\Entity\DocumentDescription;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\AgentBlockCollection;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\AgentConnectionCollection;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\WorkflowTemplateIdentifier;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Enum\ContourCaller;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Enum\RequestSource;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Result\AgentWorkflowValidationResult;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\AgentTokenGuard;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\AuthorizedTemplateSubject;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\DraftFingerprint;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\FramePostLayoutChecker;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\OperationAuthorizationGuard;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\UserAdminResolver;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\ValidationContextFactory;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\AgentTemplateMetadataValidator;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\ConvertedOutputReferenceChecker;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\GraphLimitsValidator;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\ValidationProfile;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\SaveWorkflowValidator;
use Bitrix\BizprocDesigner\Internal\Service\Container;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Controller\ActionFilter\IdempotencyFilter;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Structure\FieldsStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;

abstract class AbstractAgentRestController extends RestController
{
	/**
	 * The checks of the contour stand before idempotency, so a revoked token is refused with 403 on every
	 * path a call to an action of the contour can take - including the two where the action never executes
	 * {@see AgentTokenFilter}.
	 *
	 * The idempotency filter is moved rather than rebuilt: the same instance serves the pre- and the
	 * post-chain, because the state it sets before the action has to survive to after it. Its position in
	 * the parent list is found by type, not assumed.
	 */
	protected function getDefaultPreFilters(): array
	{
		$inheritedFilters = [];
		$idempotencyFilters = [];
		foreach (parent::getDefaultPreFilters() as $filter)
		{
			if ($filter instanceof IdempotencyFilter)
			{
				$idempotencyFilters[] = $filter;
			}
			else
			{
				$inheritedFilters[] = $filter;
			}
		}

		return [
			...$inheritedFilters,
			new AiAvailabilityFilter(),
			new AgentTokenFilter(),
			...$idempotencyFilters,
		];
	}

	/**
	 * The template of the call, judged by the rights of the caller on it.
	 *
	 * One resolver for both authorizations, because the part that decides what a call may touch is the
	 * same for both: manageableTemplate() below. What differs is only where the template comes from, and
	 * that is settled first {@see self::effectiveTemplateId()}.
	 *
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 * @throws RequiredFieldInRequestException
	 */
	protected function resolveAndAuthorize(?int $templateId = null): WorkflowTemplateIdentifier
	{
		return $this->manageableTemplate($this->effectiveTemplateId($templateId));
	}

	/**
	 * Judging the authorizing token is the caller's part, done before anything is looked up.
	 *
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 */
	private function manageableTemplate(int $templateId): WorkflowTemplateIdentifier
	{
		$userId = $this->currentUserId();

		$identifier = Container::getAgentWorkflowResolverService()->resolveByTemplateId($templateId, $userId);
		if ($identifier === null)
		{
			throw new EntityNotFoundException($templateId);
		}

		$isUserAdmin = UserAdminResolver::isAdmin($userId);
		$verdict = (new OperationAuthorizationGuard())->authorize(
			$userId,
			$identifier->documentDescription,
			$templateId,
			$isUserAdmin,
		);
		if (!$verdict->allowed)
		{
			throw new AccessDeniedException();
		}

		return $identifier;
	}

	/**
	 * Push-path counterpart of {@see self::resolveAndAuthorize()}: the same admission and the same rights,
	 * authorized exactly once and minted into the {@see AuthorizedTemplateSubject} proof the draft service
	 * consumes instead of re-checking access.
	 *
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 * @throws RequiredFieldInRequestException
	 */
	protected function resolveAuthorizedSubject(?int $templateId = null): AuthorizedTemplateSubject
	{
		return $this->authorizedSubjectFor($this->effectiveTemplateId($templateId));
	}

	/**
	 * Which template the call is about: who is calling, where the identifier comes from, and whether it has
	 * to agree with a binding.
	 *
	 * Who is calling is settled FIRST, before the binding is read at all. Compute the effective id ahead of
	 * that branch and {@see AgentTokenGuard} gets read under an application key too - which would take the
	 * template out of somebody else's binding.
	 *
	 * An absent parameter under an application key is a 400 naming the field, not a 403. There is no oracle
	 * in that: the name of a field the caller did not send says nothing about templates the caller may not
	 * see. Zero is NOT absent - the comparison is against null, not falsy - because the availability probe
	 * sends templateId 0 on purpose and has to reach the resolver and be answered with ENTITYNOTFOUND.
	 *
	 * @throws AccessDeniedException
	 * @throws RequiredFieldInRequestException
	 */
	private function effectiveTemplateId(?int $requested): int
	{
		$caller = ContourCaller::of($this->getServer());

		if ($caller === ContourCaller::Unsupported)
		{
			throw new AccessDeniedException();
		}

		if ($caller === ContourCaller::Application)
		{
			if ($requested === null)
			{
				throw new RequiredFieldInRequestException('templateId');
			}

			return $requested;
		}

		$passwordId = $this->getServer()?->getPasswordId();
		$effective = $requested ?? AgentTokenGuard::forCurrentRequest()->getBoundTemplateId($passwordId);
		if ($effective === null)
		{
			throw new AccessDeniedException();
		}

		// Fresh, non-cacheable re-check of the token against the template actually asked for: the rest auth
		// chain caches token validity for up to a day, so a revoked token still arrives here alive.
		$this->assertTokenValidForTemplate($effective);

		return $effective;
	}

	/**
	 * Subject-minting core of {@see self::resolveAuthorizedSubject()}: exactly one
	 * {@see OperationAuthorizationGuard} call per request, so the push path never re-authorizes the same
	 * subject twice.
	 *
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 */
	private function authorizedSubjectFor(int $templateId): AuthorizedTemplateSubject
	{
		$userId = (int)CurrentUser::get()->getId();

		$identifier = Container::getAgentWorkflowResolverService()->resolveByTemplateId($templateId, $userId);
		if ($identifier === null)
		{
			throw new EntityNotFoundException($templateId);
		}

		$subject = AuthorizedTemplateSubject::authorize(
			new OperationAuthorizationGuard(),
			$userId,
			$identifier,
			UserAdminResolver::isAdmin($userId),
		);
		if ($subject === null)
		{
			throw new AccessDeniedException();
		}

		return $subject;
	}

	/**
	 * Fresh, non-cacheable re-validation of the authorizing token against the requested template.
	 *
	 * The rest auth chain caches token validity for up to a day, so a revoked or expired token can
	 * pass the transport auth and still reach this controller. The refusal is therefore raised here
	 * (not as a 401 from rest): the token is re-read and checked on every call. This also closes a
	 * templateId query tampering by comparing the requested template against the token binding.
	 *
	 * @throws AccessDeniedException
	 */
	protected function assertTokenValidForTemplate(int $templateId): void
	{
		$passwordId = $this->getServer()?->getPasswordId();
		if (!AgentTokenGuard::forCurrentRequest()->isValidForTemplate($passwordId, $templateId))
		{
			throw new AccessDeniedException();
		}
	}

	protected function currentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	/**
	 * The fields the caller asked for, structured: nested ones live in the nested structures of the
	 * select, so reading it as a flat list would drop them without a word.
	 */
	protected function selectedFields(?SelectStructure $select): array
	{
		return $select?->getStructuredList() ?? [];
	}

	/**
	 * Header of the template resource, filled the same way wherever the resource is answered with, so the
	 * listing, the read and an added draft share one shape. A key names the dto property it fills.
	 *
	 * A template with no date of modification answers with null rather than with the empty string
	 * CRestUtil::convertDateTime() renders an absent date as: that reads as a date the caller failed to parse.
	 *
	 * @return array{
	 *     id: int,
	 *     name: string,
	 *     documentType: DocumentDescription,
	 *     modified: ?string,
	 *     hasDraft: bool,
	 * }
	 */
	protected function resourceHeader(WorkflowTemplateIdentifier $identifier): array
	{
		return [
			'id' => (int)$identifier->templateId,
			'name' => (string)$identifier->name,
			'documentType' => $identifier->documentDescription,
			'modified' => $identifier->modified === null
				? null
				: \CRestUtil::convertDateTime($identifier->modified),
			'hasDraft' => $identifier->draftId !== null,
		];
	}

	/**
	 * The header plus the metadata and the graph the identifier points at, so a read template and an added
	 * draft answer with one shape. Null when the graph is gone.
	 *
	 * @return array{
	 *     id: int,
	 *     name: string,
	 *     documentType: DocumentDescription,
	 *     modified: ?string,
	 *     hasDraft: bool,
	 *     description: string,
	 *     draftId: ?int,
	 *     draftFingerprint: ?string,
	 *     blocks: AgentBlockCollection,
	 *     connections: AgentConnectionCollection,
	 * }|null
	 */
	protected function templateResource(WorkflowTemplateIdentifier $identifier): ?array
	{
		$resolver = Container::getAgentWorkflowResolverService();

		$agentTemplate = $resolver->getAgentTemplate($identifier);
		if ($agentTemplate === null)
		{
			return null;
		}

		$metadata = $resolver->getEffectiveMetadata($identifier);

		return [
			...$this->resourceHeader($identifier),
			'name' => $metadata[AgentOwnedMetadata::FIELD_NAME],
			'description' => $metadata[AgentOwnedMetadata::FIELD_DESCRIPTION],
			'draftId' => $identifier->draftId,
			// Of the raw blob, never of the graph above it: the two are answered to the same caller, and the
			// caller hands this value back to the publication, which compares it against the blob it is about
			// to commit {@see DraftFingerprint}.
			'draftFingerprint' => $identifier->draftId === null
				? null
				: DraftFingerprint::of($resolver->getDraftTemplateData($identifier->draftId)),
			'blocks' => $agentTemplate->blocks,
			'connections' => $agentTemplate->connections,
		];
	}

	/**
	 * The submitted graph in the plain shape the domain validators read. Going through the dto first is
	 * what makes an unknown or a read-only field of the resource a form error instead of a silently
	 * ignored key.
	 *
	 * A form the conversion cannot read at all is read without it, with the refusals of the conversion
	 * raised by hand, so a graph is refused the same whichever path read the body
	 * {@see UnconvertibleGraphReader}. The reader is given the dto of this controller; the structure holds
	 * its own copy of the same class.
	 *
	 * @return array{blocks: mixed, connections: mixed} whatever the caller sent, judged by the validators
	 *
	 * @throws \Bitrix\Rest\V3\Exception\UnknownDtoPropertyException
	 * @throws \Bitrix\Rest\V3\Exception\Validation\DtoValidationException
	 * @throws \Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException
	 */
	protected function submittedGraph(FieldsStructure $fields): array
	{
		$submitted = UnconvertibleGraphReader::plainFields($fields->getItems(), $this->resolveDtoClass())
			?? self::plainValue($fields->convertToDto('add'));

		return [
			'blocks' => $submitted['blocks'] ?? null,
			'connections' => $submitted['connections'] ?? null,
		];
	}

	/**
	 * The blocks and the connections as the caller wrote them: what the bounds are measured on and what the
	 * addresses of their problems count positions in.
	 *
	 * @return array{blocks: mixed, connections: mixed}
	 */
	protected function rawGraph(FieldsStructure $fields): array
	{
		$items = $fields->getItems();

		return [
			'blocks' => $items['blocks'] ?? null,
			'connections' => $items['connections'] ?? null,
		];
	}

	/**
	 * The bounds of the graph, judged on the raw body before the conversion: walking it costs milliseconds
	 * where converting a graph of that size costs seconds. The domain checks the same bounds again
	 * {@see GraphLimitsValidator}.
	 *
	 * Called from the body of an action, after the token and the document access have been judged: raised
	 * earlier it would answer a revoked token with 400 instead of 403. A Result rather than a throw, because
	 * template.validate answers a graph it rejects with a report and the status 200.
	 */
	protected function validateGraphLimits(array $rawGraph): Result
	{
		return (new GraphLimitsValidator())->validate(
			blocks: $rawGraph['blocks'],
			connections: $rawGraph['connections'],
			// The entry is where the profile is chosen (TPL-02): every action of this controller is the external
			// contour, and the validators past this point never ask the source again.
			profile: ValidationProfile::ExternalContour,
		);
	}

	/**
	 * The verdict on a submitted graph, shared by the dry run and the write so both answer with the same
	 * one. Returns the accepted graph as AgentWorkflowValidationResult, or a Result carrying the problems.
	 *
	 * The context carries the published baseline the enforced-immutability and storage-editability guards
	 * judge against ({@see ValidationContextFactory}), so it is assembled here rather than passing the source
	 * alone - a bound template with no context would let a forged storage node through unchecked.
	 */
	protected function validateGraph(
		array $graph,
		WorkflowTemplateIdentifier $identifier,
		bool $isolateConverterFailure = false,
	): Result
	{
		$userId = $this->currentUserId();
		$isUserAdmin = UserAdminResolver::isAdmin($userId);
		$context = (new ValidationContextFactory())->create($identifier, RequestSource::Rest, $userId, $isUserAdmin);

		$validateResult = (new SaveWorkflowValidator(
			input: $graph,
			documentType: $identifier->documentDescription,
			context: $context,
		))->validate();

		if (!$validateResult instanceof AgentWorkflowValidationResult)
		{
			return $validateResult;
		}

		// Frame geometry is server-computed after layout, so a frame capturing a non-member, a frame over a pool
		// or two frames intersecting can only be seen here, after validation and before persist. The pools of the
		// bound graph are pinned the same way the write pins them, so the dry run and the write judge one geometry.
		$postLayoutResult = (new FramePostLayoutChecker())->check(
			$validateResult->blocks,
			$validateResult->connections,
			pools: Container::getAgentWorkflowResolverService()->getBoundPools($identifier),
		);

		if (!$postLayoutResult->isSuccess())
		{
			return $postLayoutResult;
		}

		try
		{
			$convertedDraft = Container::getAgentDraftService()->convert(
				$identifier,
				$userId,
				$validateResult->blocks,
				$validateResult->connections,
				RequestSource::Rest,
			);
		}
		catch (\Throwable $exception)
		{
			if (!$isolateConverterFailure)
			{
				throw $exception;
			}

			Container::getDefaultLogger()->error(
				'Agent graph conversion failed in the dry run for template {templateId}, user {userId}: {error}',
				[
					'templateId' => (int)($identifier->templateId ?? 0),
					'userId' => $userId,
					'error' => mb_substr(
						preg_replace('/[[:cntrl:]]+/', ' ', $exception::class . ': ' . $exception->getMessage()) ?? '',
						0,
						256,
					),
				],
			);

			return $validateResult;
		}

		$checkResult = (new ConvertedOutputReferenceChecker())->check(
			$validateResult,
			$convertedDraft,
			$graph['blocks'] ?? null,
			$context,
		);

		return $checkResult instanceof AgentWorkflowValidationResult
			? $checkResult->withConvertedDraft($convertedDraft)
			: $checkResult
		;
	}

	/** @param array{blocks: mixed, connections: mixed} $graph */
	protected function validateSubmission(
		FieldsStructure $fields,
		array $graph,
		WorkflowTemplateIdentifier $identifier,
		bool $isolateConverterFailure = false,
	): Result
	{
		$currentMetadata = Container::getAgentWorkflowResolverService()->getEffectiveMetadata($identifier);

		$metadataResult = (new AgentTemplateMetadataValidator())->validate(
			$fields->getItems(),
			$currentMetadata[AgentOwnedMetadata::FIELD_DESCRIPTION],
		);
		if (!$metadataResult->isSuccess())
		{
			return $metadataResult;
		}

		$graphResult = $this->validateGraph($graph, $identifier, $isolateConverterFailure);

		return $graphResult instanceof AgentWorkflowValidationResult
			? $graphResult->withTemplateMetadata($metadataResult->metadata)
			: $graphResult
		;
	}

	/**
	 * A dto tree turned into plain arrays. Not Dto::toArray(): it re-reads the class through reflection once
	 * per field, which on a graph at the limit of the validators costs more than the validation it feeds.
	 */
	private static function plainValue(mixed $value): mixed
	{
		if ($value instanceof Dto)
		{
			return array_map(self::plainValue(...), get_object_vars($value));
		}

		if ($value instanceof DtoCollection)
		{
			$items = [];
			foreach ($value as $item)
			{
				$items[] = self::plainValue($item);
			}

			return $items;
		}

		return is_array($value) ? array_map(self::plainValue(...), $value) : $value;
	}
}

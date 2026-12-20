<?php

namespace Bitrix\Call\Controller;

use Bitrix\Main\Loader;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Web\Json;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\ActionFilter\Scope;
use Bitrix\Main\Localization\Loc;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Call\Call;
use Bitrix\Call\Call\Registry;
use Bitrix\Call\Controller\ActionFilter\CallFollowUpAccess;
use Bitrix\Call\Controller\Exception\FollowUpNotAccessibleException;
use Bitrix\Call\Controller\Exception\InvalidDateRangeException;
use Bitrix\Call\Controller\Exception\InvalidOrderException;
use Bitrix\Call\Controller\Exception\InvalidPaginationException;
use Bitrix\Call\Controller\Exception\InvalidSelectFieldException;
use Bitrix\Call\Controller\Request\GetFollowUpRequest;
use Bitrix\Call\Controller\Request\ListFollowUpRequest;
use Bitrix\Call\DTO\FollowUp\FollowUpDto;
use Bitrix\Call\Error;
use Bitrix\Call\NotifyService;
use Bitrix\Call\Service\FollowUp\FollowUpFeed;
use Bitrix\Call\Service\FollowUp\FollowUpSources;
use Bitrix\Call\Service\FollowUpReader;
use Bitrix\Call\Track\TrackCollection;
use Bitrix\Call\Integration\AI\CallAIService;
use Bitrix\Call\Integration\AI\ChatEventLog;
use Bitrix\Call\Integration\AI\ChatMessage;
use Bitrix\Call\Integration\AI\Outcome\AISenseContent;
use Bitrix\Call\Integration\AI\Outcome\Transcription;
use Bitrix\Call\Integration\AI\Outcome\OutcomeCollection;
use Bitrix\Call\Model\CallTrackTable;
use Bitrix\Call\Model\CallAITaskTable;
use Bitrix\Call\Model\CallOutcomePropertyTable;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\DefaultLanguage;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\Meta\ClassMeta;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Exception\UnknownDtoPropertyException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;
use Bitrix\Rest\V3\Schema\Scope as V3Scope;

#[DtoType(FollowUpDto::class)]
class FollowUp extends RestController
{
	/**
	 * The MCP tool set of call.followup.get and call.followup.list. A literal and not the constant of the set:
	 * the set class loads only with aiassistant.
	 * @see \Bitrix\Call\Integration\AiAssistant\Mcp\ToolSet\FollowUpRestToolSet
	 */
	private const MCP_TOOL_SET = 'call_rest_v3_followup';

	/** The field every REST grant passes, as `id` passes at the framework: the answer stays identifiable. */
	private const GRANT_FREE_FIELD = 'callId';

	protected function init(): void
	{
		parent::init();
		Loader::includeModule('call');
		Loader::includeModule('im');

		if (!isset($this->responseLanguage))
		{
			$this->setResponseLanguage(DefaultLanguage::get());
		}
		if (!isset($this->processedScope))
		{
			$this->setProcessedScope(new V3Scope(''));
		}
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new CallFollowUpAccess(),
		];
	}

	/**
	 * @inheritDoc
	 */
	public function configureActions()
	{
		return [
			// REST + AJAX endpoints
			'get' => [
				'+prefilters' => [new Scope(Scope::AJAX | Scope::REST)]
			],
			'list' => [
				'+prefilters' => [new Scope(Scope::AJAX | Scope::REST)]
			],
			// AJAX endpoints
			'drop' => [
				'+prefilters' => [new Scope(Scope::AJAX)]
			],
			'info' => [
				'+prefilters' => [new Scope(Scope::AJAX)]
			],
			'outcome' => [
				'+prefilters' => [new Scope(Scope::AJAX)]
			],
			'debugOn' => [
				'+prefilters' => [new Scope(Scope::AJAX)]
			],
			'debugOff' => [
				'+prefilters' => [new Scope(Scope::AJAX)]
			],
			'clearDebug' => [
				'+prefilters' => [new Scope(Scope::AJAX)]
			],
		];
	}

	/**
	 * Returns full Follow-up payload for one call. REST V3 + AJAX.
	 *
	 * @restMethod call.followup.get
	 */
	#[Title('Get the follow-up of a call or of a Sync meeting')]
	#[Description(
		'The follow-up of one Bitrix24 call or Sync meeting by callId: b_call.ID, or 10000000000 + id of a Sync'
		. ' meeting page, as call.followup.list gives it. Without select - the full form with every AI block; with'
		. ' select - the fields listed and callId.',
	)]
	#[McpTool(
		toolSetCode: self::MCP_TOOL_SET,
		descriptionOverride: 'Get the follow-up of a Bitrix24 call or of a Sync meeting by callId (the callId of'
			. ' call.followup.list): meeting metadata and, without select, every AI block - transcription, overview,'
			. ' summary, insights, evaluation. Pass select to receive only the fields needed; add "source" to tell a'
			. ' call ("call") from a Sync meeting ("sync"). A portal administrator gets the follow-up of any call or'
			. ' Sync meeting.',
	)]
	public function getAction(GetFollowUpRequest $request): ArrayResponse
	{
		$user = CurrentUser::get();
		$userId = (int)$user->getId();
		$isAdmin = (bool)$user->isAdmin();
		$select = $this->grantedSelect($request->select);

		if (FollowUpSources::split($request->callId) !== null)
		{
			return $this->getOfSource($request, $select, $userId, $isAdmin);
		}

		$call = Registry::getCallWithId($request->callId);
		if (!$call)
		{
			// Anti-enumeration: non-admins get a 403 indistinguishable from "exists but no access".
			throw $isAdmin
				? new EntityNotFoundException($request->callId)
				: new FollowUpNotAccessibleException();
		}
		if (!$isAdmin && !$call->checkAccess($userId))
		{
			throw new FollowUpNotAccessibleException();
		}

		$reader = $this->reader();
		$normalizedSelect = $this->normalizeGetSelect($reader, $select);

		$result = $reader->get(
			$request->callId,
			(string)($request->mentionFormat ?? ''),
			$normalizedSelect,
		);
		if (!$result->isSuccess())
		{
			throw $isAdmin
				? new EntityNotFoundException($request->callId)
				: new FollowUpNotAccessibleException();
		}

		/** @var FollowUpDto $dto */
		$dto = $result->getData()['followUp'];

		return new ArrayResponse(['item' => $this->grantedItem($dto)]);
	}

	/**
	 * call.followup.get of an id in the range of a follow-up source. With the merge off or without the source the id
	 * is no follow-up's: a missing call, by the rule of call on every transport. The source applies its own access
	 * rules, an administrator's over REST alone ({@see readsSourcesAsAdministrator()}), and a follow-up it does not
	 * give is refused the way a missing call is.
	 *
	 * @param array<mixed>|null $select the select of the request under the grant, see {@see grantedSelect()}
	 */
	private function getOfSource(GetFollowUpRequest $request, ?array $select, int $userId, bool $isAdmin): ArrayResponse
	{
		$reader = $this->reader();
		$feed = new FollowUpFeed($reader);
		if (!$feed->hasSourceOf($request->callId))
		{
			throw $isAdmin
				? new EntityNotFoundException($request->callId)
				: new FollowUpNotAccessibleException();
		}

		$administrator = $this->readsSourcesAsAdministrator($isAdmin);
		$dto = $feed->get(
			$request->callId,
			$this->normalizeGetSelect($reader, $select),
			(string)($request->mentionFormat ?? ''),
			$userId,
			$administrator,
		);
		if ($dto === null)
		{
			// Anti-enumeration, as for a call: who reads as anybody cannot tell a missing follow-up from a closed one.
			throw $administrator
				? new EntityNotFoundException($request->callId)
				: new FollowUpNotAccessibleException();
		}

		return new ArrayResponse(['item' => $this->grantedItem($dto)]);
	}

	/**
	 * Whether a portal administrator reads the follow-ups of the sources - Sync meetings - as one: over REST alone,
	 * since REST v3 and MCP build the controller in the scope of REST. Over AJAX, the transport of the pages of the
	 * portal and of the mobile app, an administrator reads them as anybody does, as the pages of Sync have it. The
	 * calls keep the rule of call on every transport.
	 */
	private function readsSourcesAsAdministrator(bool $isAdmin): bool
	{
		return $isAdmin && $this->getScope() === static::SCOPE_REST;
	}

	/**
	 * Optional `select` of get — the same vocabulary as call.followup.list. When omitted, the
	 * legacy contract holds: full FollowUpDto with every null field preserved.
	 *
	 * @return array{paths: array<string, bool>, hasAi: bool, heavy: bool, metaOnly: bool}|null
	 * @throws InvalidSelectFieldException
	 */
	private function normalizeGetSelect(FollowUpReader $reader, ?array $select): ?array
	{
		if ($select === null)
		{
			return null;
		}

		$selectResult = $reader->validateSelect($select);
		if (!$selectResult->isSuccess())
		{
			$error = $selectResult->getErrors()[0];
			$field = (string)($error->getCustomData()['field'] ?? '');
			throw new InvalidSelectFieldException($field);
		}

		return $selectResult->getData();
	}

	/**
	 * Returns a paginated list of Follow-ups with filters and optional select. REST V3 + AJAX.
	 *
	 * @restMethod call.followup.list
	 */
	#[Title('List the follow-ups of calls and Sync meetings')]
	#[Description(
		'The follow-ups of Bitrix24 calls and Sync meetings that start within filter.startDate, one list in the order'
		. ' of startDate and callId; a Sync meeting has callId 10000000000 + id of its page. Page by page with'
		. ' pagination.afterCursor: a page may be shorter than limit, even empty, while hasMore is true.',
	)]
	#[McpTool(
		toolSetCode: self::MCP_TOOL_SET,
		descriptionOverride: 'List the follow-ups of Bitrix24 calls and Sync meetings the current user may read that'
			. ' start within filter.startDate (from, to - ISO 8601, required), optionally of one chat'
			. ' (filter.chatId); a portal administrator lists those of every user, or of one user with'
			. ' filter.participantId. Page by page with pagination.afterCursor: a page may be shorter than limit,'
			. ' even empty, while hasMore is true - go on until hasMore is false. An item carries meta fields; add'
			. ' "source" to select to tell a call ("call") from a Sync meeting ("sync"), and AI blocks only when'
			. ' needed. Shapes: filter is an object {startDate: {from, to}, participantId?, chatId?}; order is'
			. ' {startDate: "asc"|"desc"}; pagination accepts only limit and afterCursor - the afterCursor object of'
			. ' the previous answer as is; page and offset are not supported.',
	)]
	public function listAction(ListFollowUpRequest $request): ArrayResponse
	{
		$user = CurrentUser::get();
		$userId = (int)$user->getId();
		$isAdmin = (bool)$user->isAdmin();
		$select = $this->grantedSelect($request->select);
		$this->assertFilterGranted($request->filter, $isAdmin);

		$reader = $this->reader();

		$selectResult = $reader->validateSelect($select);
		if (!$selectResult->isSuccess())
		{
			$error = $selectResult->getErrors()[0];
			$field = (string)($error->getCustomData()['field'] ?? '');
			throw new InvalidSelectFieldException($field);
		}
		$normalizedSelect = $selectResult->getData();

		$dateResult = $reader->parseDateRange($request->filter);
		if (!$dateResult->isSuccess())
		{
			throw new InvalidDateRangeException($dateResult->getErrors()[0]->getMessage());
		}
		['from' => $dateFrom, 'to' => $dateTo] = $dateResult->getData();

		$rawParticipantId = 0;
		if (is_array($request->filter) && array_key_exists('participantId', $request->filter))
		{
			$rawParticipantId = $request->filter['participantId'];
			if (!is_int($rawParticipantId))
			{
				throw new InvalidRequestFieldTypeException('filter.participantId', 'int');
			}
		}
		$participantFilter = $this->resolveParticipantFilter(
			$rawParticipantId,
			$userId,
			$isAdmin,
		);

		$rawChatId = null;
		if (is_array($request->filter) && array_key_exists('chatId', $request->filter))
		{
			$rawChatId = $request->filter['chatId'];
			if (!is_int($rawChatId))
			{
				throw new InvalidRequestFieldTypeException('filter.chatId', 'int');
			}
		}

		$orderResult = $reader->validateOrder($request->order);
		if (!$orderResult->isSuccess())
		{
			throw new InvalidOrderException($request->order);
		}
		$paginationResult = $reader->validatePagination($request->pagination);
		if (!$paginationResult->isSuccess())
		{
			throw new InvalidPaginationException($request->pagination);
		}

		$result = (new FollowUpFeed($reader))->list(
			normalizedSelect: $normalizedSelect,
			from: $dateFrom,
			to: $dateTo,
			participantFilter: $participantFilter,
			order: $request->order,
			pagination: $request->pagination,
			mentionFormat: (string)($request->mentionFormat ?? ''),
			chatIds: $rawChatId !== null ? [$rawChatId] : null,
			viewerId: $userId,
			administrator: $this->readsSourcesAsAdministrator($isAdmin),
		);

		return new ArrayResponse([
			'items' => $this->grantedItems($result['items']),
			'hasMore' => $result['hasMore'],
			'afterCursor' => $result['afterCursor'],
		]);
	}

	/**
	 * Decide whose calls the requester may see in list().
	 * Admin can scope to any user (or all when participantId is 0).
	 * Regular user is silently forced to themselves so ID enumeration is impossible.
	 */
	private function resolveParticipantFilter(int $requestedParticipantId, int $currentUserId, bool $isAdmin): int
	{
		if ($isAdmin)
		{
			return $requestedParticipantId > 0 ? $requestedParticipantId : 0;
		}
		return $currentUserId;
	}

	/**
	 * The fields of the REST grant the call came with (`call[startDate:overview]`); none for an unrestricted grant,
	 * AJAX and MCP.
	 *
	 * @return list<string>
	 */
	private function grantFields(): array
	{
		return isset($this->processedScope) ? array_values($this->processedScope->fields) : [];
	}

	/**
	 * `select` under the grant, by the rule of `GrantFieldsGuard`: a path passes when the grant has the path itself or
	 * its root (a grant `overview` passes `overview.topic`, a grant `overview.topic` does not open `overview`), and
	 * `callId` passes always, as `id` does at the framework. Any other path is the 400 `UnknownDtoPropertyException`
	 * naming its root, as for a field that does not exist. The framework puts the grant into an absent `select`; an
	 * empty one is the grant too here, since `[]` would otherwise give the default fields of the method.
	 *
	 * The names of the grant are the properties of {@see FollowUpDto} (`rest.scope.list`), which are the top-level
	 * words of the select vocabulary, so the grant is a select itself. The rule is the one of syncconnector.followup.
	 *
	 * @return array<mixed>|null the select to read; the request's own without a grant with fields
	 * @throws UnknownDtoPropertyException
	 */
	private function grantedSelect(?array $select): ?array
	{
		$grant = $this->grantFields();
		if ($grant === [])
		{
			return $select;
		}
		if ($select === null || $select === [])
		{
			return $grant;
		}

		foreach ($select as $path)
		{
			// A non-string or blank entry is no field: the select check of the reader rejects it as before.
			if (is_string($path) && trim($path) !== '')
			{
				self::assertPathGranted(trim($path), $grant);
			}
		}

		return $select;
	}

	/**
	 * A filter that compares or reveals a field of an item needs the field in the grant, as the framework demands of
	 * a filter: `filter.chatId` compares `chatId`, and `filter.participantId` of a portal administrator reveals
	 * `participants` - the list is the named user's. Anybody else's `participantId` is not read, so the grant does not
	 * check it. `filter.startDate` is the range the method requires and passes as a required filter does. The grant
	 * is checked before the types of the filter, as at syncconnector.followup.list.
	 *
	 * @throws UnknownDtoPropertyException
	 */
	private function assertFilterGranted(?array $filter, bool $isAdmin): void
	{
		$grant = $this->grantFields();
		if ($grant === [] || !is_array($filter))
		{
			return;
		}

		if (array_key_exists('chatId', $filter))
		{
			self::assertPathGranted('chatId', $grant);
		}
		if ($isAdmin && array_key_exists('participantId', $filter))
		{
			self::assertPathGranted('participants', $grant);
		}
	}

	/**
	 * @param list<string> $grant
	 * @throws UnknownDtoPropertyException
	 */
	private static function assertPathGranted(string $path, array $grant): void
	{
		$root = explode('.', $path, 2)[0];
		if ($root === self::GRANT_FREE_FIELD || in_array($path, $grant, true) || in_array($root, $grant, true))
		{
			return;
		}

		throw new UnknownDtoPropertyException(ClassMeta::of(FollowUpDto::class)->shortName, $root);
	}

	/**
	 * Under a grant with fields only the keys the grant opens reach the answer, `callId` among them: the select is
	 * already narrowed, so this changes nothing unless the reader gives more than it was asked for. The item then goes
	 * as the array of the DTO, which is the same JSON; without such a grant it stays the DTO.
	 *
	 * @return FollowUpDto|array<string, mixed>
	 */
	private function grantedItem(FollowUpDto $dto): FollowUpDto|array
	{
		$roots = $this->grantRoots();
		if ($roots === [])
		{
			return $dto;
		}

		return array_intersect_key($dto->toArray(), $roots);
	}

	/**
	 * {@see grantedItem()} of every item of a page.
	 *
	 * @return DtoCollection|list<FollowUpDto|array<string, mixed>>
	 */
	private function grantedItems(DtoCollection $items): DtoCollection|array
	{
		if ($this->grantRoots() === [])
		{
			return $items;
		}

		$granted = [];
		foreach ($items as $item)
		{
			$granted[] = $this->grantedItem($item);
		}

		return $granted;
	}

	/**
	 * The top-level keys an item may have under a grant with fields: the roots of its fields and `callId`; none
	 * without such a grant.
	 *
	 * @return array<string, true>
	 */
	private function grantRoots(): array
	{
		$grant = $this->grantFields();
		if ($grant === [])
		{
			return [];
		}

		$roots = [self::GRANT_FREE_FIELD => true];
		foreach ($grant as $field)
		{
			$roots[explode('.', (string)$field, 2)[0]] = true;
		}

		return $roots;
	}

	private function reader(): FollowUpReader
	{
		return new FollowUpReader();
	}

	/**
	 * Can the caller drop this Follow-up
	 */
	private function canDeleteFollowUp(Call $call, int $userId, bool $isAdmin = false): bool
	{
		if ($isAdmin)
		{
			return true;
		}
		$roles = $call->getUserRoles([$userId]);

		return isset($roles[$userId]) && in_array($roles[$userId], ['ADMIN', 'MANAGER'], true);
	}

	/**
	 * @restMethod call.FollowUp.drop
	 * @param int $callId
	 * @return array|null
	 */
	public function dropAction(int $callId): ?array
	{
		$call = $this->getCall($callId);
		if (!$call)
		{
			return null;
		}

		if (!$this->canDeleteFollowUp($call, $this->getCurrentUser()->getId(), false))
		{
			$this->addError(new Error('access_denied', "You do not have access to this action"));
			return null;
		}

		$result = CallAIService::getInstance()->dropCallAiFollowUp($call->getId());
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());
			return null;
		}

		if ($call->getChatId())
		{
			$messages = NotifyService::getInstance()->findMessagesForCall($call->getChatId(), $callId, 1000);

			/** @var Message $message */
			foreach ($messages as $message)
			{
				$messageType = $message->getParams()->get(Params::COMPONENT_PARAMS)->getValue()['MESSAGE_TYPE'] ?? '';
				switch ($messageType)
				{
					case NotifyService::MESSAGE_TYPE_AI_OVERVIEW:
						$chat = Chat::getInstance($call->getChatId());
						$droppedMessage = ChatMessage::generateFollowUpDroppedMessage($callId, $this->getCurrentUser()->getId(), $chat);

						$message->getParams()->remove(Params::ATTACH);
						$message->setMessage($droppedMessage->getMessage());
						$message->save();

						$chat->sendPushUpdateMessage($message);
						break;

					case NotifyService::MESSAGE_TYPE_AI_FAILED:
					case NotifyService::MESSAGE_TYPE_AI_INFO:
						$message->deleteComplete();
						break;
				}
			}
		}

		return ['dropped' => 'ok'];
	}

	/**
	 * @restMethod call.FollowUp.info
	 * @param int $callId
	 * @return array<array>|null
	 */
	public function infoAction(int $callId): ?array
	{
		if ($this->getScope() !== static::SCOPE_AJAX)
		{
			$this->addError(new Error('wrong_scope', 'Scope is not supported'));
			return null;
		}

		$call = $this->getCall($callId);
		if (!$call)
		{
			return null;
		}

		$result = [];

		$result['CALL'] = [
			'ID' => $call->getId(),
			'TYPE' => $call->getType(),
			'INITIATOR_ID' => $call->getInitiatorId(),
			'PROVIDER' => $call->getProvider(),
			'STATE' => $call->getState(),
			'START_DATE' => $call->getStartDate(),
			'END_DATE' => $call->getEndDate(),
			'UUID' => $call->getUuid(),
			'RECORD_AUDIO' => $call->isAudioRecordEnabled(),
			'AI_ANALYZED' => $call->isAiAnalyzeEnabled(),
		];

		$trackList = CallTrackTable::query()
			->setSelect([
				'ID',
				'TYPE',
				'FILE_ID',
				'DISK_FILE_ID',
				'DURATION',
				'FILE_SIZE',
				'FILE_NAME',
				'FILE_MIME_TYPE',
				'CALL_ID',
			])
			->where('CALL_ID', $call->getId())
			->setOrder(['ID' => 'DESC'])
			->exec()
		;
		$result['TRACKS'] = [];
		while ($track = $trackList->fetchObject())
		{
			$result['TRACKS'][] = array_merge(
				$track->toArray(),
				[
					'DOWNLOAD_URL' => $track->getDownloadUrl(),
					'EXTERNAL_URL' => $track->getUrl(true, false, true),
				]
			);
		}

		$taskList = CallAITaskTable::query()
			->setSelect([
				'ID',
				'TYPE',
				'CALL_ID',
				'HASH',
				'TRACK_ID',
				'STATUS',
				'ERROR_CODE',
				'ERROR_MESSAGE',
				'DATE_CREATE',
				'DATE_FINISHED',
			])
			->where('CALL_ID', $call->getId())
			->setOrder(['ID' => 'DESC'])
			->exec()
		;
		$result['AI_TASK'] = [];
		while ($task = $taskList->fetchObject())
		{
			$result['AI_TASK'][] = [
				'ID' => $task->getId(),
				'TYPE' => $task->getType(),
				'CALL_ID' => $task->getCallId(),
				'HASH' => $task->getHash(),
				'TRACK_ID' => $task->getTrackId(),
				'STATUS' => $task->getStatus(),
				'ERROR_CODE' => $task->getErrorCode(),
				'ERROR_MESSAGE' => $task->getErrorMessage(),
				'DATE_CREATE' => $task->getDateCreate(),
				'DATE_FINISHED' => $task->getDateFinished(),
			];
		}

		$outcomeList = CallOutcomePropertyTable::query()
			->setSelect([
				'OUTCOME_ID' => 'OUTCOME_ID',
				'TYPE' => 'OUTCOME.TYPE',
				'TRACK_ID' => 'OUTCOME.TRACK_ID',
				'DATE_CREATE' => 'OUTCOME.DATE_CREATE',
				'CODE' => 'CODE',
				'CONTENT' => 'CONTENT',
			])
			->where('OUTCOME.CALL_ID', $call->getId())
			->setOrder(['ID' => 'DESC'])
			->exec()
		;

		$result['AI_OUTCOME'] = [];
		while ($outcome = $outcomeList->fetch())
		{
			try
			{
				$jsonData = Json::decode($outcome['CONTENT']);
			}
			catch (ArgumentException)
			{
				$jsonData = htmlspecialcharsbx($outcome['CONTENT']);
			}
			$result['AI_OUTCOME'][] = [
				'OUTCOME_ID' => $outcome['OUTCOME_ID'],
				'TRACK_ID' => $outcome['TRACK_ID'],
				'TYPE' => $outcome['TYPE'],
				'DATE_CREATE' => $outcome['DATE_CREATE'],
				'CODE' => $outcome['CODE'],
				'CONTENT' => $jsonData,
			];
		}

		return $result;
	}

	/**
	 * @restMethod call.FollowUp.outcome
	 * @param int $callId
	 * @return array<array>|null
	 */
	public function outcomeAction(int $callId): ?array
	{
		$call = $this->getCall($callId);
		if (count($this->getErrors()) > 0)
		{
			return null;
		}

		$currentUserId = $this->getCurrentUser()?->getId() ?? null;
		if (!$this->checkCallAccess($call, $currentUserId))
		{
			return null;
		}

		/** @var Transcription $transcription */
		$transcription = null;
		$outcomes = [];
		$version = 1;
		$outcomeCollection = OutcomeCollection::getOutcomesByCallId($callId);
		foreach ($outcomeCollection as $outcome)
		{
			if (isset($outcomes[$outcome->getType()]))
			{
				continue;// take only the latest outcome with content for each type
			}

			$content = $outcome->getSenseContent();
			if (!($content instanceof AISenseContent))
			{
				continue;
			}
			/** @var Transcription $transcription */
			if ($content instanceof Transcription)
			{
				$transcription = $content;
			}
			if ($content->hasContent())
			{
				$outcomes[$outcome->getType()] = $content->toRestFormat(mentionFormat: FollowUpReader::MENTION_FORMAT_BB);
				$version = max($version, $content->getVersion());
			}
		}

		// Stamp version only when at least one contentful outcome was collected, so a call
		// without a follow-up serializes to an empty object instead of {"version": 1}.
		if ($outcomes !== [])
		{
			$outcomes['version'] = $version;
		}

		if (
			!empty($outcomes['insights']['speakerEvaluationAvailable'])
			&& !empty($outcomes['insights']['speakerAnalysis'])
		)
		{
			$speakerList = $transcription?->prepareSpeakersList(0) ?? [];
			$speakerAnalysis = [];
			/** @var array{userId: int, efficiencyValue: float} $speaker */
			foreach ($outcomes['insights']['speakerAnalysis'] as $speaker)
			{
				if (!isset($speakerList[$speaker['userId']]))
				{
					continue;
				}
				$speaker['talkPercentage'] = $speakerList[$speaker['userId']]['talkPercentage'];
				$speaker['duration'] = (int)$speakerList[$speaker['userId']]['duration'];
				$speaker['durationFormat'] = $this->formatLength((int)$speakerList[$speaker['userId']]['duration']);
				$speakerAnalysis[] = $speaker;
			}

			// sort users by efficiencyValue and talkPercentage
			\Bitrix\Main\Type\Collection::sortByColumn(
				array: $speakerAnalysis,
				columns: [
					'talkPercentage' => \SORT_DESC,
					'efficiencyValue' => \SORT_DESC,
				]
			);
			$outcomes['insights']['speakerAnalysis'] = $speakerAnalysis;
		}

		$result = [
			'call' => $this->prepareCallData($call),
			'tracks' => $this->prepareTracksData($call->getId()),
			// Force an empty object ({}) rather than an empty array ([]) when there is no outcome.
			'aiOutcome' => $outcomes === [] ? new \stdClass() : $outcomes,
		];

		return ['result' => $result];
	}

	/**
	 * Setup session flag to enable record all user's call.
	 *
	 * @restMethod call.FollowUp.debugOn
	 * @param int $chatId
	 * @return array|null
	 */
	public function debugOnAction(int $chatId): ?array
	{
		$chat = Chat::getInstance($chatId);
		if (!$chat->getChatId())
		{
			$this->addError(new Error("chat_not_found", "Call chat not found"));
			return null;
		}

		$currentUserId = $this->getCurrentUser()?->getId();
		if (!$currentUserId || !$chat->checkAccess($currentUserId)->isSuccess())
		{
			$this->addError(new Error('access_denied', "You do not have access to this call chat"));
			return null;
		}

		ChatEventLog::chatDebugEnable($chat->getChatId());

		return ['debug.mode' => 'on'];
	}

	/**
	 * Removes session flag that is enabled record all user's call.
	 *
	 * @restMethod call.FollowUp.debugOff
	 * @param int $chatId
	 * @return array|null
	 */
	public function debugOffAction(int $chatId): ?array
	{
		$chat = Chat::getInstance($chatId);
		if (!$chat->getChatId())
		{
			$this->addError(new Error("chat_not_found", "Call chat not found"));
			return null;
		}

		$currentUserId = $this->getCurrentUser()?->getId();
		if (!$currentUserId || !$chat->checkAccess($currentUserId)->isSuccess())
		{
			$this->addError(new Error('access_denied', "You do not have access to this call chat"));
			return null;
		}

		ChatEventLog::chatDebugDisable($chat->getChatId());

		return ['debug.mode' => 'off'];
	}

	/**
	 * @restMethod call.FollowUp.debugClear
	 * @param int $callId
	 * @return array|null
	 */
	public function debugClearAction(int $callId): ?array
	{
		$call = $this->getCall($callId);
		if (!$call)
		{
			return null;
		}

		if ($call->getChatId())
		{
			$messages = NotifyService::getInstance()->findMessagesForCall($call->getChatId(), $callId, 1000);
			foreach ($messages as $message)
			{
				$messageType = $message->getParams()->get(Params::COMPONENT_PARAMS)->getValue()['MESSAGE_TYPE'] ?? '';
				if ($messageType === NotifyService::MESSAGE_TYPE_AI_INFO)
				{
					$message->deleteComplete();
				}
			}
		}

		return ['debug.cleaned' => 'ok'];
	}

	/**
	 * @param int $callId
	 * @return Call|null
	 */
	protected function getCall(int $callId): ?\Bitrix\Call\Call
	{
		$call = Registry::getCallWithId($callId);
		if (!$call)
		{
			$this->addError(new Error("call_not_found", "Call not found"));
			return null;
		}

		$currentUserId = $this->getCurrentUser()?->getId();
		if (!$currentUserId || !$call->checkAccess($currentUserId))
		{
			$this->addError(new Error('access_denied', "You do not have access to this call"));
			return null;
		}

		return $call;
	}

	/**
	 * @param int $userId
	 * @param \Bitrix\Call\Call $call
	 * @return bool
	 */
	protected function checkCallAccess(Call $call, ?int $userId = null): bool
	{
		if (!$userId || !$call->checkAccess($userId))
		{
			$this->addError(new Error('access_denied', "You don't have access to the call " . $call->getId() . "; (current user id: " . $userId . ")"));
			return false;
		}

		return true;
	}

	private function prepareCallData(Call $call): array
	{
		return [
			'id' => $call->getId(),
			'type' => $call->getType(),
			'initiatorId' => $call->getInitiatorId(),
			'provider' => $call->getProvider(),
			'state' => $call->getState(),
			'startDate' => $call->getStartDate(),
			'endDate' => $call->getEndDate(),
			'uuid' => $call->getUuid(),
			'recordAudio' => $call->isAudioRecordEnabled(),
		];
	}

	private function prepareTracksData(int $callId): array
	{
		$tracks = [];
		$trackCollection = TrackCollection::getRecordings($callId) ?? [];
		foreach ($trackCollection as $track)
		{
			$tracks[] = $track->toRestFormat();
		}

		return $tracks;
	}

	private function formatLength(int $duration): string
	{
		$hours = $minutes = $seconds = 0;
		if ($duration < 60)
		{
			$seconds = $duration;
		}
		else
		{
			$hours = floor($duration / 3600);
			if ($hours > 0)
			{
				$duration -= $hours * 3600;
			}
			$minutes = floor($duration / 60);
		}

		return $this->formatInterval($hours, $minutes, $seconds);
	}

	private function formatInterval(int $hours = 0, int $minutes = 0, int $seconds = 0): string
	{
		Loc::loadMessages($_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/call/lib/Integration/Chat.php');

		$result = [];
		if ($hours > 0)
		{
			$result[] = Loc::getMessage('IM_CALL_INTEGRATION_CHAT_CALL_DURATION_HOURS', [
				'#HOURS#' => $hours
			]);
		}
		if ($minutes > 0)
		{
			$result[] = Loc::getMessage('IM_CALL_INTEGRATION_CHAT_CALL_DURATION_MINUTES', [
				'#MINUTES#' => $minutes
			]);
		}
		if ($seconds > 0 && !($hours > 0))
		{
			$result[] = Loc::getMessage('IM_CALL_INTEGRATION_CHAT_CALL_DURATION_SECONDS', [
				'#SECONDS#' => $seconds
			]);
		}

		return implode(' ', $result);
	}
}

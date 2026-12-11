<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Controller\LegalRegistry;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\Command\LegalRegistry\RevokeCommand;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\Fact;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\RegistryResult;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\SubjectReference;
use Bitrix\Crm\V2\Public\Provider\LegalRegistry\CatalogProvider;
use Bitrix\Crm\V2\Public\Provider\LegalRegistry\RegistryProvider;
use Bitrix\Crm\WebForm\Manager;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Web\Uri;

/** AJAX transport for readable legal registry facts and their frozen evidence. */
final class Registry extends Controller
{
	public function __construct(?HttpRequest $request = null, private readonly ?int $userId = null)
	{
		parent::__construct($request);
	}

	public function configureActions(): array
	{
		return [
			'list' => ['prefilters' => [new ActionFilter\Authentication()]],
			'get' => ['prefilters' => [new ActionFilter\Authentication()]],
			'revoke' => ['prefilters' => [
				new ActionFilter\Authentication(),
				new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
				new ActionFilter\Csrf(),
			]],
		];
	}

	public function listAction(array $filters = [], int $limit = 50, ?int $cursor = null): array
	{
		try
		{
			$result = (new RegistryProvider())->getFilteredList($this->actorId(), $filters, $cursor, $limit);
			if (!$result->isSuccess())
			{
				return self::envelope($result);
			}
			$response = $this->project($result->getFacts());
			if ($response['errors'] !== [])
			{
				return $response;
			}

			return $response + [
				'nextCursor' => $result->getNextCursor(),
				'totalCount' => $result->getTotalCount(),
			];
		}
		catch (\Throwable)
		{
			return self::envelope(self::error('STORAGE_ERROR'));
		}
	}

	public function getAction(int $factId): array
	{
		try
		{
			$provider = new RegistryProvider();
			$result = $provider->getById($this->actorId(), $factId);
			if (!$result->isSuccess())
			{
				return self::envelope($result);
			}
			$fact = $result->getFacts()[0] ?? null;
			if ($fact === null)
			{
				return self::envelope(self::error('NOT_FOUND_OR_DENIED'));
			}
			$response = $this->project([$fact]);
			if ($response['errors'] !== [])
			{
				return $response;
			}
			$detail = $response['data'][0] + self::evidence($fact);
			$detail['canRevoke'] = $provider->getCapabilities($this->actorId(), $factId)['canRevoke'];

			return self::envelope($result, $detail);
		}
		catch (\Throwable)
		{
			return self::envelope(self::error('STORAGE_ERROR'));
		}
	}

	public function revokeAction(int $factId): array
	{
		try
		{
			$actorId = $this->actorId();
			$read = (new RegistryProvider())->getById($actorId, $factId);
			if (!$read->isSuccess())
			{
				return self::envelope($read);
			}
			if ($read->getFacts() === [])
			{
				return self::envelope(self::error('NOT_FOUND_OR_DENIED'));
			}
			$result = (new RevokeCommand($actorId, $factId))->run();

			return $result->isSuccess() ? $this->getAction($factId) : self::envelope($result);
		}
		catch (\Throwable)
		{
			return self::envelope(self::error('STORAGE_ERROR'));
		}
	}

	/** @param list<Fact> $facts */
	private function project(array $facts): array
	{
		$actorId = $this->actorId();
		$metadata = (new RegistryProvider())->getReadMetadata(
			$actorId,
			array_map(static fn(Fact $fact): int => $fact->id, $facts),
		);
		$documentPairs = [];
		foreach ($facts as $fact)
		{
			if (!isset($metadata[$fact->id]))
			{
				return self::envelope(self::error('NOT_FOUND_OR_DENIED'));
			}
			$documentPairs[] = ['documentId' => $fact->documentId, 'versionId' => $fact->versionId];
		}
		$documents = [];
		if ($documentPairs !== [])
		{
			$cards = (new CatalogProvider())->getDocumentMetadataByPairs($actorId, $documentPairs);
			if (!$cards->isSuccess())
			{
				return self::envelope((new RegistryResult())->addErrors($cards->getErrors()));
			}
			$documents = $cards->getData()['documents'];
		}
		$subjectUrls = [];
		$rows = [];
		foreach ($facts as $fact)
		{
			if (!isset($documents[$fact->documentId]))
			{
				return self::envelope(self::error('NOT_FOUND_OR_DENIED'));
			}
			$document = $documents[$fact->documentId];
			if (!isset($document['versionIds'][$fact->versionId]))
			{
				return self::envelope(self::error('NOT_FOUND_OR_DENIED'));
			}
			$subject = self::reference($fact->originalSubject);
			if ($metadata[$fact->id]['subjectReadable'])
			{
				$key = $subject['typeId'] . ':' . $subject['id'];
				if (!array_key_exists($key, $subjectUrls))
				{
					$subjectUrls[$key] = Container::getInstance()->getRouter()
						->getItemDetailUrl($subject['typeId'], $subject['id'])?->getUri();
				}
				if ($subjectUrls[$key] !== null)
				{
					$subject['url'] = $subjectUrls[$key];
				}
			}
			$url = self::documentUrl($fact->documentId, $fact->versionId);
			$document = ['id' => $fact->documentId, 'name' => $document['name']];
			$version = ['id' => $fact->versionId, 'number' => $fact->versionNumber];
			if ($url !== null)
			{
				$document['url'] = $url;
				$version['url'] = $url;
			}
			$source = [
				'id' => $fact->sourceId,
				'formId' => $fact->formId,
				'submissionId' => $fact->submissionId,
				'name' => $fact->sourceName,
				'state' => $metadata[$fact->id]['sourceState'],
			];
			if ($metadata[$fact->id]['sourceUrl'] !== null)
			{
				$source['url'] = $metadata[$fact->id]['sourceUrl'];
			}
			$rows[] = [
				'id' => $fact->id,
				'subject' => $subject,
				'document' => $document,
				'version' => $version,
				'context' => 'crm_form',
				'acceptedAt' => $fact->acceptedAt->format(DATE_ATOM),
				'expiresAt' => $fact->expiresAt?->format(DATE_ATOM),
				'status' => $fact->status,
				'source' => $source,
			];
		}

		return self::envelope(new RegistryResult(), $rows);
	}

	private static function evidence(Fact $fact): array
	{
		$events = [];
		foreach ($fact->events as $event)
		{
			$events[] = [
				'id' => $event['id'],
				'kind' => $event['kind'],
				'actorId' => $event['actorId'],
				'date' => $event['date']->format(DATE_ATOM),
				'serverTime' => $event['serverTime']->format(DATE_ATOM),
			];
		}

		return [
			'presentedAt' => $fact->presentedAt->format(DATE_ATOM),
			'effectiveText' => $fact->effectiveText,
			'effectiveLabel' => $fact->effectiveLabel,
			'substitutions' => $fact->substitutions,
			'contentHash' => $fact->contentHash,
			'textHash' => $fact->textHash,
			'timezone' => $fact->timezone,
			'expiryRule' => [
				'kind' => $fact->expiryRule->kind,
				'unit' => $fact->expiryRule->unit,
				'amount' => $fact->expiryRule->amount,
				'date' => $fact->expiryRule->date,
			],
			'documentId' => $fact->documentId,
			'versionId' => $fact->versionId,
			'formId' => $fact->formId,
			'submissionId' => $fact->submissionId,
			'events' => $events,
			'revokedBy' => $fact->revokedBy,
			'revokedAt' => $fact->revokedAt?->format(DATE_ATOM),
			'originalSubject' => self::reference($fact->originalSubject),
			'originalBindings' => array_map(self::reference(...), $fact->originalBindings),
			'resultId' => $fact->resultId,
			'activityId' => $fact->activityId,
			'languageId' => $fact->languageId,
		];
	}

	private static function reference(SubjectReference $reference): array
	{
		return ['typeId' => $reference->entityTypeId, 'id' => $reference->entityId];
	}

	private static function documentUrl(int $documentId, int $versionId): ?string
	{
		$path = Manager::getUrl();
		if (!is_string($path) || !str_starts_with($path, '/') || str_starts_with($path, '//'))
		{
			return null;
		}

		return (new Uri($path))->addParams([
			'legal_document' => 'card',
			'documentId' => $documentId,
			'versionId' => $versionId,
		])->getUri();
	}

	private function actorId(): int
	{
		return $this->userId ?? (int)($this->getCurrentUser()?->getId() ?? 0);
	}

	private static function envelope(RegistryResult $result, ?array $data = null): array
	{
		$errors = [];
		foreach ($result->getErrors() as $error)
		{
			$errors[] = ['code' => $error->getCode(), 'message' => $error->getMessage()];
		}

		return ['data' => $result->isSuccess() ? $data : null, 'errors' => $errors];
	}

	private static function error(string $code): RegistryResult
	{
		return (new RegistryResult())->addError(new Error('', $code));
	}
}

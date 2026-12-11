<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;
use Bitrix\BIConnector\Internal\Services\RowRule\ExternalTableTypeReader;
use Bitrix\BIConnector\Internal\Services\RowRule\TableDescriptionLoaderInterface;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Applies the changes of the links between table rows that come with the save of a table group or of the rights
 * slider. The first error stops the work: the caller rolls the whole save back.
 *
 * Removing or changing a link takes the restriction off the rows of the child table, so it needs the right to do it;
 * the interface warns the person before the save. Adding a link only narrows the access. The links are written by the
 * service of the links as it is.
 */
class TableLinkChangeService
{
	public const ACTION_SET = 'set';
	public const ACTION_REMOVE = 'remove';

	public const KIND_ADD = 'add';
	public const KIND_REMOVE = 'remove';
	public const KIND_CHANGE = 'change';
	public const KIND_NOOP = 'noop';

	public const MAX_CHANGES = 500;

	private const LINK_KEYS = ['fieldCode', 'parentTableCode', 'parentFieldCode'];
	/** Writes in this order: a removed link frees its table before another one is linked to it. */
	private const WRITE_ORDER = [self::KIND_REMOVE, self::KIND_CHANGE, self::KIND_ADD];

	private readonly TableLinkRepository $repository;
	private readonly TableDescriptionLoaderInterface $loader;
	private readonly ExternalTableTypeReader $types;
	private readonly TableLinkErrorPresenter $presenter;
	private readonly ?TableLinkService $linkService;

	/**
	 * @param TableLinkService|null $linkService Writes the links; by default the service of the links on the
	 *     validator of the call.
	 */
	public function __construct(
		?TableLinkRepository $repository = null,
		?TableDescriptionLoaderInterface $loader = null,
		?ExternalTableTypeReader $types = null,
		?TableLinkErrorPresenter $presenter = null,
		?TableLinkService $linkService = null,
	)
	{
		$this->repository = $repository ?? new TableLinkRepository();
		$this->loader = $loader ?? new BatchTableDescriptionLoader();
		$this->types = $types ?? new ExternalTableTypeReader();
		$this->presenter = $presenter ?? new TableLinkErrorPresenter();
		$this->linkService = $linkService;
	}

	/**
	 * Parses the changes as they come from the interface. The same change repeated - in the slider it comes in every
	 * group of the table - is taken once; different changes of one table are an error.
	 *
	 * @return Result Data: ['changes' => list<array{tableCode: string, action: string, link?: array{fieldCode:
	 *     string, parentTableCode: string, parentFieldCode: string}}>]. The error is a UserFacingError
	 *     PAYLOAD_INVALID.
	 */
	public static function normalize(mixed $tableLinks): Result
	{
		$result = new Result();
		if (!is_array($tableLinks) || !array_is_list($tableLinks) || count($tableLinks) > self::MAX_CHANGES)
		{
			return $result->addError(self::payloadError());
		}

		$changes = [];
		foreach ($tableLinks as $tableLink)
		{
			$change = self::normalizeChange($tableLink);
			if ($change instanceof Error)
			{
				return $result->addError($change);
			}

			$tableCode = $change['tableCode'];
			if (isset($changes[$tableCode]) && $changes[$tableCode] !== $change)
			{
				return $result->addError(self::payloadError($tableCode));
			}

			$changes[$tableCode] = $change;
		}

		return $result->setData(['changes' => array_values($changes)]);
	}

	/**
	 * Applies the changes. Runs inside the transaction of the caller and opens none of its own: on an error the caller
	 * rolls back everything it has written, the links included.
	 *
	 * @param array $changes The changes of normalize().
	 * @param string[] $tablesInGroup The tables of the changes their groups hold before the save or after it:
	 *     a change of another table came in a group without it and is refused.
	 * @param bool $canWiden The person may remove and change the links.
	 * @param int $userId The author of the change.
	 *
	 * @return Result Data: ['isChanged' => bool]. The error is a UserFacingError.
	 */
	public function apply(array $changes, array $tablesInGroup, bool $canWiden, int $userId): Result
	{
		$result = new Result();

		$planned = $this->plan($changes, $tablesInGroup, $canWiden);
		if (!$planned->isSuccess())
		{
			return $result->addErrors($planned->getErrors());
		}

		['plan' => $plan, 'validator' => $validator] = $planned->getData();
		if (empty($plan))
		{
			return $result->setData(['isChanged' => false]);
		}

		// The checks of every write read the links from one read of them, kept up to date by the writes themselves.
		$linkService = $this->linkService ?? new TableLinkService(
			new TableLinkSnapshot($this->repository->findAll()),
			$validator,
		);
		$isChanged = false;
		// The removals go first and by one deletion: they free the tables the changes and the additions may need.
		$removedCodes = array_map('strval', array_keys(array_filter(
			$plan,
			static fn(array $step): bool => $step['kind'] === self::KIND_REMOVE,
		)));
		if ($removedCodes !== [])
		{
			$linkService->removeMany($removedCodes);
			$isChanged = true;
		}

		foreach (self::WRITE_ORDER as $kind)
		{
			foreach ($plan as $tableCode => $step)
			{
				if ($step['kind'] !== $kind || $kind === self::KIND_REMOVE)
				{
					continue;
				}

				$written = match ($kind)
				{
					self::KIND_CHANGE => $linkService->update((string)$tableCode, $step['link'], $userId),
					self::KIND_ADD => $linkService->add($step['link'], $userId),
				};
				if (!$written->isSuccess())
				{
					return $result->addError($this->presentError($written, $step['link'] ?? $step['saved']));
				}

				$isChanged = true;
			}
		}

		return $result->setData(['isChanged' => $isChanged]);
	}

	/**
	 * The checks of apply() by the saved links and the saved rights, and nothing written: the caller asks it before
	 * the steps of a save it cannot roll back, so that an error apply() would give anyway comes before them. The
	 * graph of the links is checked as the writes of apply() would leave it, on a copy of the saved links.
	 *
	 * @param array $changes The changes of normalize().
	 * @param string[] $tablesInGroup See apply().
	 * @param bool $canWiden The person may remove and change the links.
	 *
	 * @return Result The error is a UserFacingError, the one apply() would give.
	 */
	public function check(array $changes, array $tablesInGroup, bool $canWiden): Result
	{
		$planned = $this->plan($changes, $tablesInGroup, $canWiden);
		if (!$planned->isSuccess())
		{
			return (new Result())->addErrors($planned->getErrors());
		}

		return $this->checkGraph($planned->getData()['plan']);
	}

	/**
	 * The writes of the plan in the order of apply(), each checked by the graph of the links before it and then made
	 * on a copy of the saved links read by one query.
	 *
	 * @param array<string, array{kind: string, link: TableLink|null, saved: TableLink|null}> $plan
	 *
	 * @return Result The error is a UserFacingError CYCLE or TOO_DEEP.
	 */
	private function checkGraph(array $plan): Result
	{
		$result = new Result();
		if (empty($plan))
		{
			return $result;
		}

		$snapshot = new TableLinkSnapshot($this->repository->findAll());
		$graph = new TableLinkGraph($snapshot);
		foreach (self::WRITE_ORDER as $kind)
		{
			foreach ($plan as $tableCode => $step)
			{
				if ($step['kind'] !== $kind)
				{
					continue;
				}

				if ($kind === self::KIND_REMOVE)
				{
					$snapshot->forget((string)$tableCode);

					continue;
				}

				$link = $step['link'];
				$error = $graph->check($link->getTableCode(), $link->getParentTableCode());
				if ($error !== null)
				{
					return $result->addError($this->presentError((new Result())->addError($error), $link));
				}

				$snapshot->put($link);
			}
		}

		return $result;
	}

	/**
	 * @return Result Data: ['plan' => array<string, array{kind: string, link: TableLink|null, saved:
	 *     TableLink|null}>, 'validator' => TableLinkValidator]. The error is a UserFacingError.
	 */
	private function plan(array $changes, array $tablesInGroup, bool $canWiden): Result
	{
		$result = new Result();

		$isInGroup = array_flip($tablesInGroup);
		foreach ($changes as $change)
		{
			$tableCode = $change['tableCode'];
			if (!isset($isInGroup[$tableCode]))
			{
				return $result->addError($this->presenter->present(
					TableLinkError::create(TableLinkError::PAYLOAD_INVALID, ['tableCode' => $tableCode]),
				));
			}
		}

		// The source types and descriptions of the tables the validator asks about are read at once, not per change.
		$validatedCodes = self::getValidatedTableCodes($changes);
		$types = new MemoExternalTableTypeReader($this->types);
		$types->preload($validatedCodes);
		if ($this->loader instanceof BatchTableDescriptionLoader)
		{
			$this->loader->preload($validatedCodes);
		}

		$validator = new TableLinkValidator(new MemoTableDescriptionLoader($this->loader), $types);

		$savedLinks = $this->repository->findByTableCodes(array_column($changes, 'tableCode'));
		$plan = [];
		foreach ($changes as $change)
		{
			$tableCode = $change['tableCode'];
			$saved = $savedLinks[$tableCode] ?? null;
			$kind = self::classify($change, $saved);
			if ($kind === self::KIND_NOOP)
			{
				continue;
			}

			$link = $kind === self::KIND_REMOVE ? null : self::buildLink($change);
			if ($link !== null)
			{
				$validation = $validator->validate($link);
				if (!$validation->isSuccess())
				{
					return $result->addError($this->presentError($validation, $link));
				}
			}

			$plan[$tableCode] = ['kind' => $kind, 'link' => $link, 'saved' => $saved];
		}

		$isWidening = array_filter($plan, static fn(array $step): bool => $step['kind'] !== self::KIND_ADD) !== [];
		if ($isWidening && !$canWiden)
		{
			return $result->addError(
				$this->presenter->present(TableLinkError::create(TableLinkError::ACCESS_DENIED)),
			);
		}

		return $result->setData(['plan' => $plan, 'validator' => $validator]);
	}

	/**
	 * @return string[] The tables of the changes that set a link and the parents of these links.
	 */
	private static function getValidatedTableCodes(array $changes): array
	{
		$tableCodes = [];
		foreach ($changes as $change)
		{
			if (isset($change['link']['parentTableCode']))
			{
				$tableCodes[] = $change['tableCode'];
				$tableCodes[] = $change['link']['parentTableCode'];
			}
		}

		return array_values(array_unique($tableCodes));
	}

	/**
	 * @return array|Error The change; the error is a UserFacingError PAYLOAD_INVALID.
	 */
	private static function normalizeChange(mixed $tableLink): array|Error
	{
		if (!is_array($tableLink))
		{
			return self::payloadError();
		}

		$tableCode = self::readString($tableLink, 'tableCode');
		if ($tableCode === null || $tableCode === '')
		{
			return self::payloadError();
		}

		if (mb_strlen($tableCode) > TableLinkValidator::MAX_LENGTH)
		{
			return self::payloadError($tableCode);
		}

		$action = $tableLink['action'] ?? null;
		if ($action === self::ACTION_REMOVE)
		{
			return ['tableCode' => $tableCode, 'action' => self::ACTION_REMOVE];
		}

		if ($action !== self::ACTION_SET || !is_array($tableLink['link'] ?? null))
		{
			return self::payloadError($tableCode);
		}

		$link = [];
		foreach (self::LINK_KEYS as $key)
		{
			$link[$key] = self::readString($tableLink['link'], $key);
		}

		foreach ($link as $value)
		{
			if ($value === null || mb_strlen($value) > TableLinkValidator::MAX_LENGTH)
			{
				return self::payloadError($tableCode);
			}
		}

		return ['tableCode' => $tableCode, 'action' => self::ACTION_SET, 'link' => $link];
	}

	/**
	 * @return string|null Trimmed; null when the value is not a string or a number.
	 */
	private static function readString(array $fields, string $key): ?string
	{
		$value = $fields[$key] ?? '';
		if (is_bool($value) || !is_scalar($value))
		{
			return null;
		}

		return trim((string)$value);
	}

	private static function classify(array $change, ?TableLink $saved): string
	{
		if ($change['action'] === self::ACTION_REMOVE)
		{
			return $saved === null ? self::KIND_NOOP : self::KIND_REMOVE;
		}

		if ($saved === null)
		{
			return self::KIND_ADD;
		}

		$link = $change['link'];
		$isSame =
			$link['fieldCode'] === $saved->getFieldCode()
			&& $link['parentTableCode'] === $saved->getParentTableCode()
			&& $link['parentFieldCode'] === $saved->getParentFieldCode()
		;

		return $isSame ? self::KIND_NOOP : self::KIND_CHANGE;
	}

	private static function buildLink(array $change): TableLink
	{
		return TableLinkService::buildLink(['tableCode' => $change['tableCode'], ...$change['link']]);
	}

	private function presentError(Result $failed, TableLink $link): Error
	{
		return $this->presenter->present(
			$failed->getErrors()[0],
			$link->getTableCode(),
			$link->getParentTableCode(),
		);
	}

	private static function payloadError(?string $tableCode = null): Error
	{
		return (new TableLinkErrorPresenter())->present(
			TableLinkError::create(
				TableLinkError::PAYLOAD_INVALID,
				$tableCode === null ? [] : ['tableCode' => $tableCode],
			),
		);
	}
}

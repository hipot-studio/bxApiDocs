<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Analytics;

use Bitrix\Bizproc\Public\Service\Analytics\Dictionary;
use Bitrix\Main\Analytics\AnalyticsEvent;
use LogicException;

/**
 * A product analytics event of bizproc before it is handed to main.
 *
 * The p parameters take the slots p1..p5 in the order they are added, and an empty value leaves its slot
 * empty, so a parameter keeps its position in every event of one name. main refuses a pair with a second
 * underscore - silently in production, with an exception in debug mode - so an underscore of a value turns
 * into a dash here and the setters of main get valid pairs only.
 */
final class BizprocEvent
{
	private const MAX_PARAMS = 5;

	private ?string $section = null;
	private ?string $type = null;
	private ?string $status = null;
	private ?int $userId = null;
	/** @var list<string|null> the pair of every slot taken, null for an empty value */
	private array $params = [];

	public function __construct(
		private readonly string $event,
		private readonly string $category,
	)
	{
	}

	public function section(string $section): self
	{
		$this->section = $section;

		return $this;
	}

	public function type(string $type): self
	{
		$this->type = $type;

		return $this;
	}

	public function status(string $status): self
	{
		$this->status = $status;

		return $this;
	}

	public function userId(?int $userId): self
	{
		$this->userId = $userId;

		return $this;
	}

	/**
	 * Takes the next p slot. Zero is a value and is written; an empty string takes the slot and is not.
	 *
	 * @throws LogicException for a key with an underscore and for a sixth parameter
	 */
	public function param(string $key, string|int $value): self
	{
		if (str_contains($key, '_'))
		{
			throw new LogicException("The key of a p parameter must not contain an underscore: {$key}");
		}

		if (count($this->params) >= self::MAX_PARAMS)
		{
			throw new LogicException('An analytics event has no more than ' . self::MAX_PARAMS . ' p parameters');
		}

		$value = str_replace('_', '-', (string)$value);
		$this->params[] = $value === '' ? null : $key . '_' . $value;

		return $this;
	}

	public function toAnalyticsEvent(): AnalyticsEvent
	{
		$event = new AnalyticsEvent($this->event, Dictionary::TOOL, $this->category);

		if ($this->section !== null)
		{
			$event->setSection($this->section);
		}

		if ($this->type !== null)
		{
			$event->setType($this->type);
		}

		if ($this->status !== null)
		{
			$event->setStatus($this->status);
		}

		if ($this->userId !== null)
		{
			$event->setUserId($this->userId);
		}

		foreach ($this->params as $index => $pair)
		{
			if ($pair !== null)
			{
				self::setP($event, $index + 1, $pair);
			}
		}

		return $event;
	}

	/**
	 * The event as main exports it, with the user and the portal its log line carries and the export does not.
	 */
	public function toArray(): array
	{
		return $this->toAnalyticsEvent()->exportToArray() + [
			'userId' => $this->userId,
			'dbname' => self::portalDbName(),
		];
	}

	private static function setP(AnalyticsEvent $event, int $slot, string $pair): void
	{
		match ($slot)
		{
			1 => $event->setP1($pair),
			2 => $event->setP2($pair),
			3 => $event->setP3($pair),
			4 => $event->setP4($pair),
			5 => $event->setP5($pair),
		};
	}

	/**
	 * Read the way the constructor of AnalyticsEvent reads it, which keeps the value to itself.
	 */
	private static function portalDbName(): ?string
	{
		$dbName = \defined('BX24_DB_NAME') ? BX24_DB_NAME : null;

		return $dbName && is_string($dbName) ? $dbName : null;
	}
}

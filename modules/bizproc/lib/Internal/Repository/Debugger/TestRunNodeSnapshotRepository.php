<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\Debugger;

use Bitrix\Bizproc\Internal\Model\Debugger\TestRunNodeSnapshotTable;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Json;

/**
 * The private snapshot of a protected test run: every executable node of the launched version gets an opaque
 * alias, its label and, for a block of the canvas, the id of the block. The trace keeps the alias alone.
 *
 * @phpstan-type Snapshot array{
 *     draftId: int,
 *     draftRevision: int,
 *     templateFingerprint: string,
 *     triggerName: string,
 *     nodes: array<string, array{name: string, displayLabel: string, blockId?: string}>,
 * }
 */
final class TestRunNodeSnapshotRepository
{
	private const ALIAS_PREFIX = 'n_';
	private const DELETE_CHUNK_SIZE = 500;

	public static function fingerprint(array $templateData): string
	{
		return hash('sha256', Json::encode($templateData));
	}

	/**
	 * @return Snapshot
	 * @throws SystemException when the version gives no unambiguous map: a node without a name, two nodes of one
	 *     name, a trigger not found
	 */
	public static function build(int $draftId, int $draftRevision, array $templateData, string $triggerName): array
	{
		$nodes = [];
		foreach ((array)($templateData['TEMPLATE'] ?? []) as $root)
		{
			// the root is the service activity of the process and never a node of the scheme
			self::collectNodes((array)($root['Children'] ?? []), true, $nodes);
		}
		if (!isset($nodes[$triggerName]))
		{
			throw new SystemException('The launch snapshot does not contain the trigger.');
		}

		$aliased = [];
		foreach ($nodes as $name => $node)
		{
			do
			{
				$alias = self::ALIAS_PREFIX . bin2hex(random_bytes(16));
			}
			while (isset($nodes[$alias]) || isset($aliased[$alias]));

			$aliased[$alias] = $node;
		}

		return [
			'draftId' => $draftId,
			'draftRevision' => $draftRevision,
			'templateFingerprint' => self::fingerprint($templateData),
			'triggerName' => $triggerName,
			'nodes' => $aliased,
		];
	}

	/** The alias of a node by its own name, or the alias itself; null when the snapshot does not prove the link. */
	public static function alias(?array $snapshot, string $identity): ?string
	{
		if ($identity === '' || $snapshot === null)
		{
			return null;
		}

		foreach ($snapshot['nodes'] ?? [] as $alias => $node)
		{
			if ($alias === $identity || ($node['name'] ?? null) === $identity)
			{
				return (string)$alias;
			}
		}

		return null;
	}

	/** The raw name of a node of the snapshot by its alias. */
	public static function nameOf(?array $snapshot, string $alias): ?string
	{
		$name = $snapshot['nodes'][$alias]['name'] ?? null;

		return is_string($name) ? $name : null;
	}

	/**
	 * What the editor is given: the version, the labels and the blocks of the canvas. The names of the nodes are
	 * not listed apart, yet the id of a block is the name of its node and a label falls back to the name: the
	 * answer goes to the owner of the session allowed to publish the template alone.
	 */
	public static function publicProjection(array $snapshot): array
	{
		$nodes = [];
		foreach ($snapshot['nodes'] ?? [] as $alias => $node)
		{
			$nodes[$alias] = ['displayLabel' => (string)$node['displayLabel']];
			if (isset($node['blockId']))
			{
				$nodes[$alias]['blockId'] = (string)$node['blockId'];
			}
		}

		return [
			'draftId' => (int)$snapshot['draftId'],
			'draftRevision' => (int)$snapshot['draftRevision'],
			'versionFingerprint' => (string)$snapshot['templateFingerprint'],
			'templateFingerprint' => (string)$snapshot['templateFingerprint'],
			'nodes' => $nodes,
		];
	}

	public function find(int $sessionId): ?array
	{
		if ($sessionId <= 0)
		{
			return null;
		}

		$row = TestRunNodeSnapshotTable::getByPrimary($sessionId, ['select' => ['SNAPSHOT']])->fetch();
		if ($row === false)
		{
			return null;
		}

		// read on the way of a run too, the resume of a later hit among them: a broken snapshot proves no link
		// and must not stop the run, so its traces are kept without aliases
		try
		{
			$snapshot = Json::decode($row['SNAPSHOT']);
		}
		catch (ArgumentException $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return null;
		}

		return is_array($snapshot) ? $snapshot : null;
	}

	/**
	 * The snapshot is written once, with the session it belongs to, and never changes afterwards.
	 *
	 * @throws SystemException
	 */
	public function add(int $sessionId, array $snapshot): void
	{
		$result = TestRunNodeSnapshotTable::add([
			'DEBUG_SESSION_ID' => $sessionId,
			'SNAPSHOT' => Json::encode($snapshot),
		]);
		if (!$result->isSuccess())
		{
			throw new SystemException(
				'Saving the launch snapshot failed: ' . implode('; ', $result->getErrorMessages()),
			);
		}
	}

	/**
	 * One statement for a portion of the sessions: the cleanup of the journal runs it inside its transaction.
	 *
	 * @param int[] $sessionIds
	 * @throws ArgumentException
	 */
	public function deleteBySessionIds(array $sessionIds): void
	{
		$sessionIds = array_values(array_filter(array_map('intval', $sessionIds), static fn(int $id): bool => $id > 0));
		foreach (array_chunk($sessionIds, self::DELETE_CHUNK_SIZE) as $chunk)
		{
			TestRunNodeSnapshotTable::deleteByFilter(['@DEBUG_SESSION_ID' => $chunk]);
		}
	}

	/**
	 * Removes the snapshots of the sessions the filter selects, the filter naming the fields of the session through
	 * the SESSION reference. Only protected test runs carry a snapshot, so the selection stays small.
	 *
	 * @throws ArgumentException
	 */
	public function deleteBySessionFilter(array $filter): void
	{
		$sessionIds = array_column(
			TestRunNodeSnapshotTable::getList(['select' => ['DEBUG_SESSION_ID'], 'filter' => $filter])->fetchAll(),
			'DEBUG_SESSION_ID',
		);
		$this->deleteBySessionIds($sessionIds);
	}

	/** @param array<string, array{name: string, displayLabel: string, blockId?: string}> $nodes */
	private static function collectNodes(array $children, bool $isCanvasLevel, array &$nodes): void
	{
		foreach ($children as $child)
		{
			if (!is_array($child))
			{
				continue;
			}

			$name = $child['Name'] ?? null;
			if (!is_string($name) || $name === '' || isset($nodes[$name]))
			{
				throw new SystemException('The launch snapshot has missing or duplicate node identities.');
			}

			$title = $child['Properties']['Title'] ?? null;
			$nodes[$name] = [
				'name' => $name,
				'displayLabel' => is_string($title) && $title !== '' ? $title : $name,
			];
			if ($isCanvasLevel)
			{
				$nodes[$name]['blockId'] = $name;
			}

			self::collectNodes((array)($child['Children'] ?? []), false, $nodes);
		}
	}
}

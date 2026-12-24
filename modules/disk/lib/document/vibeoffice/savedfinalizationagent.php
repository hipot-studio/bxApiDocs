<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Connection\DepartingSources;
use Bitrix\Disk\Document\Vibeoffice\Connection\PlatformNamespace;
use Bitrix\Disk\Document\Vibeoffice\Connection\PlatformSource;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookProcessor;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\Callback;
use Throwable;

/**
 * Completes a saved delivery whose version is written but whose completion failed after the platform got the
 * applied answer. The platform does not repeat such a delivery, so Disk repeats it the way the platform would.
 */
final class SavedFinalizationAgent
{
	private const RETRY_INTERVAL = 60;

	/** The completion usually waits for another delivery of the document, which the platform repeats meanwhile. */
	private const RETRY_WINDOW = 86400;

	/**
	 * The fields the repeat of a written save is decided by. The links, the editor history and the actions are not
	 * read once the version is written, and the history alone may take megabytes no agent name holds.
	 */
	private const KEPT_FIELDS = [
		'host_doc_key', 'snapshot_seq', 'source', 'editor_key', 'rev', 'origin_unknown', 'restored', 'occurred_at',
		'session_finalization', 'newer_rooms_contain_snapshot_v1', 'accept_saved_trash_defer_v1', 'filetype',
	];

	/** A kept value longer than this is not a valid one; such a delivery is not completed by Disk. */
	private const MAX_VALUE_LENGTH = 255;

	/**
	 * Schedules the completion once per written delivery: the name depends on the delivery alone, so a repeat finds
	 * the pending completion instead of adding another one.
	 */
	public static function schedule(int $ledgerId, array $payload): bool
	{
		try
		{
			$kept = self::keptFields($payload);
			if ($kept === null)
			{
				return false;
			}
			// The window ends at a whole day, so every repeat of the delivery on the same day names the same agent.
			$until = (intdiv(time(), self::RETRY_WINDOW) + 2) * self::RETRY_WINDOW;

			return (bool)\CAgent::AddAgent(
				self::callback($ledgerId, $kept, $until),
				'disk',
				'N',
				self::RETRY_INTERVAL,
				existError: false,
			);
		}
		catch (Throwable)
		{
			return false;
		}
	}

	/** The identity of the save, bounded; null when it has a value no valid delivery has. */
	private static function keptFields(array $payload): ?array
	{
		$kept = array_intersect_key($payload, array_flip(self::KEPT_FIELDS));
		foreach ($kept as $value)
		{
			if (!($value === null || is_bool($value) || is_int($value)
				|| (is_string($value) && strlen($value) <= self::MAX_VALUE_LENGTH)))
			{
				return null;
			}
		}
		// Only the first user names the author of the version.
		$user = is_array($payload['users'] ?? null) ? ($payload['users'][0] ?? null) : null;
		if (is_int($user) || (is_string($user) && preg_match('/^[0-9]{1,10}$/D', $user) === 1))
		{
			$kept['users'] = [$user];
		}

		return $kept;
	}

	public static function run(int $ledgerId, array $payload, int $until): ?Callback
	{
		$delivery = null;
		try
		{
			$delivery = DeliveryTable::getById($ledgerId)->fetch();
			if (!$delivery || $delivery['EVENT'] !== WebhookProcessor::EVENT_SAVED
				|| $delivery['OUTCOME'] !== DeliveryTable::OUTCOME_APPLIED
				|| !in_array($delivery['STATUS'], [DeliveryTable::STATUS_APPLIED, DeliveryTable::STATUS_DONE], true))
			{
				return null;
			}
			$source = self::source((string)$delivery['NAMESPACE']);
			if ($source !== null)
			{
				$processor = new WebhookProcessor(supportsSavedApplyAck: true, sources: [$source]);
				if ($processor->completeWrittenSave((int)$delivery['DELIVERY_ID'], $payload)->isSuccess())
				{
					return null;
				}
			}
		}
		catch (Throwable)
		{
			// The next run repeats the delivery.
		}
		if (time() < $until)
		{
			return self::callback($ledgerId, $payload, $until);
		}
		try
		{
			LoggerProvider::get('disk.vibeoffice.webhook')->error('vibeoffice webhook diagnostic', [
				'operation' => 'saved',
				'code' => 'delivery_exception',
				'event' => WebhookProcessor::EVENT_SAVED,
				'delivery_id' => $delivery['DELIVERY_ID'] ?? null,
				'stage' => 'finalize',
				'reason_code' => 'finalization_failed',
			]);
		}
		catch (Throwable)
		{
			// Diagnostics must not keep the agent.
		}

		return null;
	}

	/** The platform source the delivery came from, while Disk still accepts it. */
	private static function source(string $namespace): ?PlatformSource
	{
		$configuration = ServiceLocator::getInstance()->get('disk.vibeofficeConfiguration');
		$server = $configuration->getServer();
		$candidates = [];
		foreach ([$configuration->getWebhookSecret(), $configuration->getPreviousWebhookSecret()] as $secret)
		{
			if (is_string($secret) && $secret !== '')
			{
				$candidates[] = PlatformSource::current($server, $secret);
			}
		}
		$namespaces = new PlatformNamespace($configuration);
		foreach ([...$candidates, ...(new DepartingSources())->active(time())] as $candidate)
		{
			if (in_array($namespace, $namespaces->deliveryValues($candidate->namespace), true))
			{
				return $candidate;
			}
		}

		return null;
	}

	private static function callback(int $ledgerId, array $payload, int $until): Callback
	{
		return new Callback([self::class, 'run'], [$ledgerId, $payload, $until]);
	}
}

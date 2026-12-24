<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\HistoryBackfill;

use Bitrix\Main\Diag\LoggerFactory;
use Psr\Log\LoggerInterface;

/**
 * Journal of the history passes: one record per step with the numbers of a load measurement and nothing of the
 * letters themselves. Failures of single letters come as a counter of the step, not as records of their own.
 */
class BackfillLog
{
	public const CHANNEL = 'mail.historyBackfill';

	public function __construct(private readonly ?LoggerInterface $logger = null)
	{
	}

	public function step(string $stepper, StepReport $r, int $mailboxId): void
	{
		$context = [
			'stepper' => $this->shortName($stepper),
			'stage' => $r->stage,
			'mailboxId' => $mailboxId,
			'read' => $r->read,
			'rows' => $r->rows,
			'duration' => round($r->duration, 3),
			'failed' => $r->failed,
			'oversized' => $r->oversized,
			'status' => $r->status,
		];
		$message =
			'History backfill step {stepper}: stage {stage}, mailbox {mailboxId}, read {read}, rows {rows},'
			. ' duration {duration} s, failed {failed}'
		;

		$logger = $this->logger ?? (new LoggerFactory())->createById(self::CHANNEL);
		if ($r->error !== null)
		{
			$context['error'] = $r->error;
			$logger->error($message . ', broken off by {error}', $context);

			return;
		}
		if ($r->failed > 0)
		{
			$logger->warning($message, $context);

			return;
		}

		$logger->info($message, $context);
	}

	private function shortName(string $class): string
	{
		$position = strrpos($class, '\\');

		return $position === false ? $class : substr($class, $position + 1);
	}
}

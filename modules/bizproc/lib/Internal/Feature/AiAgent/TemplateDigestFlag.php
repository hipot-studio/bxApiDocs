<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Feature\AiAgent;

use Bitrix\Bizproc\Internal\Service\TemplateDigest\TemplateDigestFillSchedulerInterface;
use Bitrix\Bizproc\Internal\Service\TemplateDigest\TemplateDigestRepository;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Rollback switch of the prepared data of the AI agent templates: switched off, the grid reads the template
 * bodies as before and the writer only deletes the prepared data.
 *
 * The class name is the key of the stored state of the flag: renaming or moving the class while the flag is alive
 * silently drops a switched-off state.
 */
final class TemplateDigestFlag extends AbstractFlag
{
	private const LOGGER_ID = 'bizproc.feature.template_digest';

	public function enabledByDefault(): bool
	{
		return true;
	}

	/**
	 * While the flag is off the writer only deletes, so a row kept from before the switch-off could outlive
	 * a body written past the writer; no row survives the switch-off instead.
	 *
	 * Nothing may escape: the package does not catch what a hook throws.
	 */
	protected function onDisable(): void
	{
		try
		{
			$repository = ServiceLocator::getInstance()->get(TemplateDigestRepository::class);
			if ($repository->isAvailable())
			{
				$repository->deleteAll();
			}
		}
		catch (\Throwable $exception)
		{
			$this->getLogger()->error(
				'Cannot delete the template digests on the switch-off: {message}',
				['message' => $exception->getMessage()],
			);
		}
	}

	/**
	 * The switch-off left no digests, so the fill derives them all again. A pass left unfinished by the
	 * switch-off starts over: its cursor is past templates whose rows the switch-off deleted.
	 */
	protected function onEnable(): void
	{
		try
		{
			ServiceLocator::getInstance()->get(TemplateDigestFillSchedulerInterface::class)->restart();
		}
		catch (\Throwable $exception)
		{
			$this->getLogger()->error(
				'Cannot schedule the fill of the template digests: {message}',
				['message' => $exception->getMessage()],
			);
		}
	}

	private function getLogger(): LoggerInterface
	{
		return (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
	}
}

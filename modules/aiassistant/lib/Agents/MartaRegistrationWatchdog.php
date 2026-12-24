<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Agents;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Config\MartaRegistrationDefault;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Handler\RegisterMartaHandler;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Throwable;

/**
 * Holds one invariant of the portal: a Marta that is supposed to be registered is registered, and
 * the option the other modules read says so. On a BitrixGPT portal the invariant is the reverse:
 * there is no Marta bot at all.
 *
 * Unlike the agent that finishes the registration, this one never removes itself: the invariant
 * can break again later, and a portal that lost its bot has nobody else to notice.
 */
final class MartaRegistrationWatchdog
{
	/**
	 * No leading backslash on purpose: the agent renews itself by this very string, and a name
	 * that differs from the registered one by a slash gives a second row in the agent queue.
	 * Built from `self::class` so a rename cannot break the pair.
	 */
	public const AGENT_CALL = self::class . '::run();';

	private const MODULE_ID = 'aiassistant';

	/**
	 * @return string Own call: the agent is permanent and never returns an empty string.
	 */
	public static function run(): string
	{
		self::updateCommands();

		try
		{
			self::ensureRegistration();
		}
		catch (Throwable $exception)
		{
			self::logFailure($exception);
		}

		self::updateCommands();

		return self::AGENT_CALL;
	}

	private static function updateCommands(): void
	{
		try
		{
			ImBot::updateRegisterCommands();
		}
		catch (Throwable $exception)
		{
			self::logFailure($exception);
		}
	}

	private static function logFailure(Throwable $exception): void
	{
		try
		{
			self::getLogger()?->warning(
				'Marta registration watchdog failed, the agent will retry: {message}',
				[
					'exception' => $exception::class,
					'message' => $exception->getMessage(),
				],
			);
		}
		catch (Throwable)
		{
		}
	}

	/**
	 * The rule is asked first because it is the only answer that can stop the pass and the cheapest
	 * to get: three reads memoized within the process against a live check that builds the bot
	 * aggregate and pulls in im and imbot. A portal the rule never covers - a boxed one or a zone
	 * other than the default - would otherwise pay the whole live check every hour to do nothing.
	 *
	 * Healing keeps its reach: a portal whose bot id is stored while the bot or its command is gone
	 * is healed exactly where the rule is true - on an explicit 'Y' or under the applicable default -
	 * and those are the only states the pass could act upon before.
	 *
	 * The BitrixGPT condition goes before the rule: it reverses the invariant, and the rule would
	 * answer 'no' on such a portal and stop the pass before the bot is removed.
	 */
	private static function ensureRegistration(): void
	{
		if (Feature::getInstance()->isBitrixGptV2EnabledForPortal())
		{
			self::ensureAbsence();

			return;
		}

		if (!MartaRegistrationDefault::shouldRegister())
		{
			return;
		}

		if (!ServiceLocator::getInstance()->get(AiBot::class)->isRegistered())
		{
			if (!RegisterMartaHandler::activateMarta())
			{
				// Activation reports a refusal by returning false, without throwing: a busy
				// register lock, an absent messenger, a bot the messenger did not create. Nothing
				// else logs it, and a portal stuck here is exactly the one the invariant is for.
				self::getLogger()?->warning('Marta registration watchdog could not activate the bot');

				return;
			}

			self::getLogger()?->info('Marta registration watchdog registered the bot');
		}

		self::reconcileOptionWithLiveRegistration();
	}

	/**
	 * No mark of a portal already handled: the pass repeats until the bot is gone, so a removal that
	 * failed or a portal where v2 was turned on later is picked up by the next one. The registration
	 * option is left as it is - with v2 turned off the bot comes back by the same rule as before.
	 */
	private static function ensureAbsence(): void
	{
		if (ImBot::getBotId() <= 0)
		{
			return;
		}

		if (ImBot::getValidatedBotId() <= 0)
		{
			// The id outlived its bot row, and every reader of it would still see a Marta.
			ImBot::setBotId(0);
			self::getLogger()?->info('Marta registration watchdog reset the id of a bot that no longer exists');

			return;
		}

		if (!ServiceLocator::getInstance()->get(AiBot::class)->unregister())
		{
			self::getLogger()?->warning('Marta registration watchdog could not remove the bot on a BitrixGPT portal');

			return;
		}

		self::getLogger()?->info('Marta registration watchdog removed the bot on a BitrixGPT portal');
	}

	/**
	 * Brings the option in line with a registration that is confirmed alive.
	 *
	 * The write cannot be tied to the activation of this very pass: an activation that throws on
	 * its way out leaves the bot registered and the row unwritten, and every later pass leaves
	 * early on the live state. The readers of the option - the left menu of intranet and the
	 * morning briefing of imbot - would keep treating such a portal as one without Marta.
	 *
	 * Two conditions keep the write where it belongs: an explicit value of an administrator is
	 * never overwritten, and a portal the default does not cover keeps no row at all - its bot was
	 * registered by hand, not by this rule.
	 */
	private static function reconcileOptionWithLiveRegistration(): void
	{
		if (MartaRegistrationDefault::getSavedOptionValue() !== null)
		{
			return;
		}

		if (!MartaRegistrationDefault::shouldRegister())
		{
			return;
		}

		Option::set(
			self::MODULE_ID,
			MartaRegistrationDefault::OPTION_NAME,
			MartaRegistrationDefault::ENABLED_VALUE,
		);

		self::getLogger()?->info('Marta registration watchdog wrote the registration option');
	}

	/**
	 * The logger of the module, the one the log switch of its settings page turns on. A logger of
	 * its own would answer to a separate switch nobody knows to look for, and the whole point of
	 * these lines is a portal where the invariant keeps failing.
	 *
	 * Null on any failure to build it: the first caller is the catch block of the pass, and a
	 * logger that throws there would take the agent down with it.
	 */
	private static function getLogger(): ?TracedLogger
	{
		try
		{
			return ServiceLocator::getInstance()->get(TracedLogger::class);
		}
		catch (Throwable)
		{
			return null;
		}
	}
}

<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\EventHandler\DocumentGenerator;

use Bitrix\Crm\Integration\DocumentGenerator\DataProvider\CrmEntityDataProvider;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Event;

/**
 * The fields of a provider the module of the documents offers to choose for a template
 * (`documentgenerator.api.dataprovider.getProviderFields`, the window of the placeholders and REST) come without the
 * fields of a provider of CRM closed to the user in some pipeline of the type: there is no record to tell the
 * pipeline. The user is the one of the hit; an administrator, a switch that is off and a call with no user get the
 * fields whole.
 *
 * The event is the one the platform sends after every action of the controller; only the list of the fields is read.
 *
 * @internal
 */
final class ProviderFieldsHandler
{
	public const EVENT_TYPE = 'Bitrix\DocumentGenerator\Controller\DataProvider::onAfterAction';

	private const ACTION_FIELDS = 'getproviderfields';
	private const RESULT_FIELDS = 'fields';
	private const FIELD_PLACEHOLDER = 'placeholder';
	private const ARGUMENT_PROVIDER = 'provider';

	public static function onAfterAction(Event $event): void
	{
		$action = $event->getParameter('action');
		$result = $event->getParameter('result');
		if (
			!$action instanceof Action
			|| mb_strtolower($action->getName()) !== self::ACTION_FIELDS
			|| !is_array($result)
			|| !is_array($result[self::RESULT_FIELDS] ?? null)
		)
		{
			return;
		}

		$fields = self::withoutClosedFields(
			$result[self::RESULT_FIELDS],
			(string)($action->getArguments()[self::ARGUMENT_PROVIDER] ?? ''),
			(int)Container::getInstance()->getContext()->getUserId(),
		);
		if (count($fields) !== count($result[self::RESULT_FIELDS]))
		{
			$result[self::RESULT_FIELDS] = $fields;
			$event->setParameter('result', $result);
		}
	}

	/**
	 * The fields of the answer (`placeholder`, `title`, `provider`, `options`) without the ones closed to the reader.
	 *
	 * @param array<int, mixed> $fields
	 * @return list<mixed>
	 */
	public static function withoutClosedFields(array $fields, string $providerClassName, int $readerId): array
	{
		$providerClassName = ltrim($providerClassName, '\\');
		if (
			$readerId <= 0
			|| $providerClassName === ''
			|| !is_subclass_of($providerClassName, CrmEntityDataProvider::class)
		)
		{
			return array_values($fields);
		}

		return array_values(array_filter(
			$fields,
			static fn ($field): bool => !is_array($field) || !$providerClassName::isChainClosedToReader(
				[(string)($field[self::FIELD_PLACEHOLDER] ?? '')],
				$readerId,
				null,
			),
		));
	}
}

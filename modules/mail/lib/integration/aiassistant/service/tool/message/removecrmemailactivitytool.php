<?php

declare(strict_types=1);

namespace Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message;

use Bitrix\AiAssistant\Definition\Tool\Contract\ToolContract;
use Bitrix\AiAssistant\Exceptions\McpException;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Mail\Helper\Message\MessageActions;
use Bitrix\Main\SystemException;

class RemoveCrmEmailActivityTool extends ToolContract
{
	public const ACTION_NAME = 'remove_crm_email_activity';

	public function __construct(
		TracedLogger $tracedLogger,
	)
	{
		parent::__construct($tracedLogger);
	}

	public function getName(): string
	{
		return self::ACTION_NAME;
	}

	public function getDescription(): string
	{
		return
			"Removes the CRM activities linked to a mail message that the user may delete. "
			. "Unlinks the email from CRM entities (deals, leads, contacts, companies); once no activity "
			. "is left, adds the sender to the CRM auto-binding exclusion list to prevent "
			. "future auto-linking (same behavior as the 'Unlink from CRM' action in the mail UI). "
			. "When activities of other users remain, the result has complete=false and the counts. "
			. "Requires the message identifier obtained from the search_emails tool."
		;
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'messageId' => [
					'type' => 'integer',
					'description' => 'Identifier of the mail message to remove CRM activity from.',
					'minimum' => 1,
				],
			],
			'required' => ['messageId'],
			'additionalProperties' => false,
		];
	}

	public function canList(int $userId): bool
	{
		return true;
	}

	public function canRun(int $userId): bool
	{
		return true;
	}

	protected function executeStructured(int $userId, ...$args): array
	{
		$messageId = (int)($args['messageId'] ?? 0);

		if ($messageId <= 0)
		{
			throw new McpException('Parameter messageId is required and must be a positive integer.');
		}

		try
		{
			$result = MessageActions::removeCrmActivity(
				messageId: $messageId,
				userId: $userId,
			);
		}
		catch (SystemException $e)
		{
			throw new McpException($e->getMessage(), previous: $e);
		}

		if (!$result->isSuccess())
		{
			$errors = $result->getErrors();

			throw new McpException($errors[0]->getMessage());
		}

		$data = $result->getData();
		$response = [
			'success' => true,
			'messageId' => $messageId,
			'complete' => ($data['complete'] ?? true) === true,
			'deletedCount' => (int)($data['deletedCount'] ?? 0),
			'totalCount' => (int)($data['totalCount'] ?? 0),
		];
		if (!$response['complete'])
		{
			$response['note'] = 'Only the CRM activities the user may delete were deleted; the others stay in CRM'
				. ' and the message stays bound to them.';
		}

		return $response;
	}
}


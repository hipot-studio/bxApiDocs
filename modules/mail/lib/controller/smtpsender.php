<?php

namespace Bitrix\Mail\Controller;

use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Mail\Sender\AdministrativeDeleter;
use Bitrix\Main\Mail\Sender\AdministrativeProvider;
use Bitrix\Mail\Helper\Mailbox\AdminSmtpMailboxOverview;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\Helper\SmtpSenderOverview;
use Bitrix\Mail\Helper\SmtpSenderSearch;
use Bitrix\Mail\Helper\SmtpSenderEditor;

class SmtpSender extends Controller
{
	protected function getDefaultPreFilters(): array
	{
		return [
			new ActionFilter\Authentication(),
			new ActionFilter\Scope(ActionFilter\Scope::AJAX),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			new ActionFilter\Csrf(),
		];
	}

	public function listAction(array $params = []): ?array
	{
		if (!$this->checkAdmin())
		{
			return null;
		}
		$attentionOnly = self::parseBoolean(
			array_key_exists('attentionOnly', $params) ? $params['attentionOnly'] : false,
		);
		if ($attentionOnly === null)
		{
			$this->addError(new Error('Invalid sender settings.', 'INVALID_PARAMS'));

			return null;
		}
		$params['attentionOnly'] = $attentionOnly;
		try
		{
			$params['search'] = SmtpSenderSearch::normalize(
				array_key_exists('search', $params) ? $params['search'] : ''
			);
		}
		catch (\InvalidArgumentException)
		{
			$this->addError(new Error('Invalid sender settings.', 'INVALID_PARAMS'));

			return null;
		}
		try
		{
			return $this->createOverview()->getList($params);
		}
		catch (\Throwable)
		{
			$this->addError(new Error('SMTP sender operation failed.', 'SENDER_READ_FAILED'));

			return null;
		}
	}

	public function countAction($attentionOnly = 'false', string $search = ''): ?array
	{
		$result = $this->listAction([
			'attentionOnly' => $attentionOnly, 'limit' => 1, 'search' => $search, 'countOnly' => true,
		]);

		return $result === null ? null : ['total' => $result['total'], 'attentionCount' => $result['attentionCount']];
	}

	public function formAction(int $senderId): ?array
	{
		return $this->checkAdmin() ? $this->respond((new SmtpSenderEditor())->getForm($senderId)) : null;
	}

	public function saveAction(int $senderId, array $patch = []): ?array
	{
		if (!$this->checkAdmin())
		{
			return null;
		}
		if (array_key_exists('isPublic', $patch))
		{
			$isPublic = self::parseBoolean($patch['isPublic']);
			if ($isPublic === null)
			{
				$this->addError(new Error('Invalid sender settings.', 'INVALID_PATCH'));

				return null;
			}
			$patch['isPublic'] = $isPublic;
		}

		return $this->respond($this->createEditor()->save($senderId, $patch));
	}

	protected function createOverview(): SmtpSenderOverview
	{
		return new SmtpSenderOverview();
	}

	protected function createEditor(): SmtpSenderEditor
	{
		return new SmtpSenderEditor();
	}

	public function linkedPageAction(
		int $mailboxId,
		?string $cursor = null,
		int $limit = 20,
		$attentionOnly = 'false',
	): ?array
	{
		if (!$this->checkAdmin())
		{
			return null;
		}
		$attentionOnly = self::parseBoolean($attentionOnly);
		if ($mailboxId <= 0 || $limit < 1 || $limit > 20
			|| ($cursor !== null && ($cursor === '' || strlen($cursor) > 2048)))
		{
			$this->addError(new Error('Invalid sender settings.', 'INVALID_PARAMS'));

			return null;
		}
		if ($attentionOnly === null)
		{
			$this->addError(new Error('Invalid sender settings.', 'INVALID_PARAMS'));

			return null;
		}
		try
		{
			$filter = AdminSmtpMailboxOverview::getNativeFilterData(
				'MAIL_EMPLOYEE_MAILBOX_LIST',
				$attentionOnly,
			);

			return $this->createLinkedOverview()->getLinkedPage(
				$mailboxId,
				$cursor,
				$limit,
				$filter,
				$attentionOnly,
			);
		}
		catch (\InvalidArgumentException)
		{
			$this->addError(new Error('Invalid sender settings.', 'INVALID_PARAMS'));
		}
		catch (\Throwable)
		{
			$this->addError(new Error('SMTP sender operation failed.', 'SENDER_READ_FAILED'));
		}

		return null;
	}

	public function mailboxCountAction(): ?array
	{
		if (!$this->checkAdmin())
		{
			return null;
		}
		try
		{
			$filter = AdminSmtpMailboxOverview::getNativeFilterData('MAIL_EMPLOYEE_MAILBOX_LIST', false);
			$result = $this->createLinkedOverview()->getList($filter, 1, PHP_INT_MAX, false);

			return ['attentionCount' => (int)$result['attentionCount']];
		}
		catch (\Throwable)
		{
			$this->addError(new Error('SMTP sender operation failed.', 'SENDER_READ_FAILED'));

			return null;
		}
	}

	protected function createLinkedOverview(): AdminSmtpMailboxOverview
	{
		return new AdminSmtpMailboxOverview();
	}

	private static function parseBoolean(mixed $value): ?bool
	{
		if (in_array($value, [true, 1, '1', 'true'], true))
		{
			return true;
		}
		if (in_array($value, [false, 0, '0', 'false', ''], true))
		{
			return false;
		}

		return null;
	}

	public function deleteAction(
		int $senderId,
		?string $expectedLinkType = null,
		?int $expectedMailboxId = null,
	): ?array
	{
		if (!$this->checkAdmin())
		{
			return null;
		}
		if ($expectedLinkType === null)
		{
			if ($expectedMailboxId !== null)
			{
				$this->addError(new Error('Invalid sender settings.', 'INVALID_PARAMS'));

				return null;
			}

			return $this->respond($this->createDeleter()->delete($senderId));
		}
		if (!in_array($expectedLinkType, ['independent', 'mailbox', 'mailbox_missing'], true)
			|| ($expectedLinkType === 'independent' && $expectedMailboxId !== null)
			|| ($expectedLinkType !== 'independent' && ($expectedMailboxId === null || $expectedMailboxId <= 0))
			|| $senderId <= 0
		)
		{
			$this->addError(new Error('Invalid sender settings.', 'INVALID_PARAMS'));

			return null;
		}
		try
		{
			$sender = $this->createProvider()->getById($senderId);
			if ($sender === null)
			{
				$this->addError(new Error('Sender not found.', 'SENDER_NOT_FOUND'));

				return null;
			}
			$isLinked = $sender['parentModuleId'] === 'mail' && (int)$sender['parentId'] > 0;
			$currentMailboxId = $isLinked ? (int)$sender['parentId'] : null;
			$currentType = $isLinked
				? ($this->mailboxExists($currentMailboxId) ? 'mailbox' : 'mailbox_missing')
				: 'independent'
			;
			if ($currentType !== $expectedLinkType || $currentMailboxId !== $expectedMailboxId)
			{
				$this->addError(new Error('Sender relation changed.', 'SENDER_RELATION_CHANGED'));

				return null;
			}

			return $this->respond($this->createDeleter()->delete($senderId, [
				'moduleId' => $sender['parentModuleId'],
				'id' => $sender['parentId'],
			]));
		}
		catch (\Throwable)
		{
			$this->addError(new Error('SMTP sender operation failed.', 'SENDER_READ_FAILED'));

			return null;
		}
	}

	protected function createProvider(): AdministrativeProvider
	{
		return new AdministrativeProvider();
	}

	protected function createDeleter(): AdministrativeDeleter
	{
		return new AdministrativeDeleter();
	}

	protected function mailboxExists(int $mailboxId): bool
	{
		return (bool)MailboxTable::query()->setSelect(['ID'])->where('ID', $mailboxId)->fetch();
	}

	private function checkAdmin(): bool
	{
		if (!CurrentUser::get()->isAdmin())
		{
			$this->addError(new Error('Access denied.', 'ACCESS_DENIED'));

			return false;
		}

		if (!\Bitrix\Mail\Helper\SmtpAdminCapability::isAvailable())
		{
			$this->addError(new Error('SMTP sender operation failed.', 'SMTP_ADMIN_UNAVAILABLE'));

			return false;
		}

		return true;
	}

	private function respond(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}
}

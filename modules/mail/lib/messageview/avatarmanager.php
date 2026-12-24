<?php
namespace Bitrix\Mail\MessageView;

use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Helper\MailAccess;
use Bitrix\Mail\Helper\Message;
use Bitrix\Mail\Helper\Message\Loader\QueryBuilder;
use Bitrix\Mail\Integration\HumanResources\ActiveEmployeeIdFilter;
use Bitrix\Mail\Internal\Service\Sender\Avatar\RecipientSenderAvatarResolver;
use Bitrix\Mail\Internal\Service\Sender\Avatar\SenderAddress;
use Bitrix\Mail\Internal\Service\Sender\Avatar\SenderAvatarViewModelBuilder;
use Bitrix\Mail\Internal\Service\User\UserAddressLookup;
use Bitrix\Mail\Internals\MailContactTable;
use Bitrix\Mail\Internals\MailboxDirectoryTable;
use Bitrix\Mail\Internals\SenderAvatarTable;
use Bitrix\Mail\Internals\Service\Mailbox\EmailNormalizer;
use Bitrix\Mail\MailMessageUidTable;
use Bitrix\Main;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

class AvatarManager
{
	private $currentUserId;
	private string $messageAccessToken;
	private \Closure $filterActiveEmployeeIds;
	private bool $resolveRecipientAvatars;
	private ?RecipientSenderAvatarResolver $recipientResolver;

	/**
	 * @param bool $resolveRecipientAvatars Recipients of the batch get the shared photo of their address through
	 *                                      an accessible incoming message from it. Off - the former behavior.
	 */
	public function __construct(
		$currentUserId = null,
		string $messageAccessToken = '',
		?\Closure $filterActiveEmployeeIds = null,
		bool $resolveRecipientAvatars = false,
		?RecipientSenderAvatarResolver $recipientResolver = null,
	)
	{
		$this->currentUserId = $currentUserId;
		$this->messageAccessToken = $messageAccessToken;
		$this->filterActiveEmployeeIds = $filterActiveEmployeeIds
			?? static fn(array $userIds): ?array => (new ActiveEmployeeIdFilter())->filter($userIds)
		;
		$this->resolveRecipientAvatars = $resolveRecipientAvatars;
		$this->recipientResolver = $recipientResolver;
	}

	public static function getAvatarKeyByString($string): ?string
	{
		foreach (Message::parseAddressList($string) as $candidate)
		{
			$address = new Main\Mail\Address($candidate);
			if ($address->validate())
			{
				return $address->getEmail();
			}
		}

		return null;
	}

	public function getAvatarParamsFromEmails($filedFromList)
	{
		$messages = [];
		foreach ($filedFromList as $filed)
		{
			$messages[] = [
				'FIELD_FROM' => $filed,
				'FIELD_TO' => '',
				'FIELD_CC' => '',
				'FIELD_BCC' => '',
			];
		}

		return $this->getAvatarParamsFromMessagesHeaders($messages);
	}

	public function getAvatarParamsFromMessagesHeaders($messages)
	{
		$mailsNames = $this->getEmailsNames($messages);
		$senderAvatarCandidates = $this->collectSenderAvatarCandidates($messages);
		$incomingMessageIds = array_fill_keys($this->fetchIncomingMessageIds($senderAvatarCandidates), true);
		$senderAvatarCandidates = array_intersect_key($senderAvatarCandidates, $incomingMessageIds);
		$senderEmails = array_values(array_unique(array_column($senderAvatarCandidates, 'normalized')));

		$recipientMode = $this->resolveRecipientAvatars && Feature::isSenderAvatarAvailable();
		$recipientCandidates = $recipientMode ? $this->collectRecipientCandidates($messages) : [];
		$settings = null;
		$employeeEmails = $senderEmails;
		if ($recipientMode && ($senderEmails !== [] || $recipientCandidates !== []))
		{
			// One read of the settings and one employee check serve the senders and the recipients together.
			$settings = $this->fetchSenderAvatarSettings(array_values(array_unique(array_merge(
				$senderEmails,
				array_values($recipientCandidates),
			))));
			$recipientCandidates = array_filter(
				$recipientCandidates,
				static fn(string $normalized): bool => (int)($settings[$normalized]['RESOURCE_ID'] ?? 0) > 0,
			);
			$employeeEmails = array_values(array_unique(array_merge(
				$senderEmails,
				array_values($recipientCandidates),
			)));
		}

		$mailContacts = $this->fetchMailContacts(array_map(
			function ($item)
			{
				return $item['email'];
			},
			$mailsNames
		));
		$employeeAvatars = $this->fetchEmployeeAvatars($employeeEmails);
		if ($employeeAvatars === null)
		{
			$senderAvatarCandidates = [];
			$recipientCandidates = [];
			$employeeAvatars = [];
		}
		foreach ($senderAvatarCandidates as $candidate)
		{
			$employee = $employeeAvatars[$candidate['normalized']] ?? null;
			if ($employee === null)
			{
				continue;
			}
			$key = $candidate['key'];
			$mailContacts[$key] = array_merge($mailContacts[$key] ?? [], $employee, [
				'EMAIL' => $key,
				'IS_EMPLOYEE' => true,
			]);
		}
		$employeeRecipientKeys = [];
		foreach ($recipientCandidates as $key => $normalized)
		{
			$employee = $employeeAvatars[$normalized] ?? null;
			if ($employee === null)
			{
				continue;
			}
			$mailContacts[$key] = array_merge($mailContacts[$key] ?? [], $employee, [
				'EMAIL' => $key,
				'IS_EMPLOYEE' => true,
			]);
			$employeeRecipientKeys[$key] = true;
			unset($recipientCandidates[$key]);
		}

		$mailContacts = $this->fillFileIdColumn($mailContacts);
		$senderAvatarEmails = array_fill_keys(array_column($senderAvatarCandidates, 'key'), true);

		foreach ($mailsNames as $email => $data)
		{
			if (!empty($mailContacts[$email]))
			{
				if (
					(!$data['name'] || strcasecmp($data['name'], $data['email']) === 0)
					&& !empty($mailContacts[$email]['NAME'])
					&& $mailContacts[$email]['NAME'] !== $mailContacts[$email]['EMAIL']
				)
				{
					$mailsNames[$email]['name'] = $mailContacts[$email]['NAME'];
				}
				$mailsNames[$email]['mailContact'] = $mailContacts[$email];
			}
			else
			{
				$mailsNames[$email]['mailContact'] = [
					'EMAIL' => $data['email'],
					'NAME' => $data['name'],
				];
			}
			if (isset($employeeRecipientKeys[$email]))
			{
				$mailsNames[$email]['SOURCE'] = 'employee';
			}
			if (isset($senderAvatarEmails[$email]))
			{
				$mailsNames[$email]['SOURCE'] = !empty($mailsNames[$email]['mailContact']['IS_EMPLOYEE'])
					? 'employee'
					: (!empty($mailsNames[$email]['mailContact']['FILE_ID']) ? 'contact' : 'initials')
				;
			}
		}

		$batchUrls = $this->appendSenderAvatars($mailsNames, $senderAvatarCandidates, $settings);
		if ($recipientMode)
		{
			$this->appendRecipientAvatars(
				$mailsNames,
				$messages,
				$senderAvatarCandidates,
				$recipientCandidates,
				$batchUrls,
				$settings ?? [],
			);
		}

		return $mailsNames;
	}

	/**
	 * Shared photos of addresses that come without letters, the way the address book of the compose form shows
	 * them: an address gets the url through an accessible incoming letter from it, as a recipient of a letter
	 * does. An employee keeps the profile, and an address without such a letter keeps its own avatar.
	 *
	 * @param string[] $emails
	 * @return array<string, string> Normalized address => url of the shared photo.
	 */
	public function getSharedPhotoUrlsForAddresses(array $emails): array
	{
		if (!Feature::isSenderAvatarAvailable())
		{
			return [];
		}

		$normalizer = new EmailNormalizer();
		$addresses = [];
		foreach ($emails as $email)
		{
			$address = $normalizer->normalize((string)$email);
			if ($address !== null)
			{
				$addresses[$address] = $address;
			}
		}
		if ($addresses === [])
		{
			return [];
		}

		$settings = $this->fetchSenderAvatarSettings(array_values($addresses));
		$withPhoto = array_values(array_filter(
			$addresses,
			static fn(string $address): bool => (int)($settings[$address]['RESOURCE_ID'] ?? 0) > 0,
		));
		if ($withPhoto === [])
		{
			return [];
		}

		// An employee check that cannot answer closes the shared photo, as it does in the letters.
		$employees = $this->fetchEmployeeAvatars($withPhoto);
		if ($employees === null)
		{
			return [];
		}
		$candidates = array_values(array_diff($withPhoto, array_keys($employees)));
		if ($candidates === [])
		{
			return [];
		}

		try
		{
			$witnesses = $this->resolveRecipientWitnesses($candidates, [], []);
		}
		catch (\Throwable $exception)
		{
			$this->logRecipientResolutionFailure($exception);

			return [];
		}

		$urls = [];
		foreach ($candidates as $address)
		{
			$messageId = (int)($witnesses[$address] ?? 0);
			if ($messageId > 0)
			{
				$revision = (int)($settings[$address]['REVISION'] ?? 0);
				$urls[$address] = $this->createRecipientAvatarUrl($messageId, $revision);
			}
		}

		return $urls;
	}

	/**
	 * Recipients of the letters the user can open, by raw key of the address, without the own address of the
	 * mailbox of the letter.
	 *
	 * @return array<string, string> Raw address => normalized address.
	 */
	private function collectRecipientCandidates(array $messages): array
	{
		$candidates = [];
		$normalizer = new EmailNormalizer();
		foreach ($messages as $message)
		{
			if ((int)($message['ID'] ?? 0) <= 0 || empty($message['__access_level']))
			{
				continue;
			}

			$ownEmail = $normalizer->normalize((string)($message['__email'] ?? ''));
			foreach (['FIELD_TO', 'FIELD_CC', 'FIELD_BCC'] as $field)
			{
				foreach ($this->extractMailsNamesFrom((string)($message[$field] ?? '')) as $address)
				{
					$normalized = $normalizer->normalize($address['email']);
					if ($normalized !== null && $normalized !== $ownEmail)
					{
						$candidates[$address['email']] = $normalized;
					}
				}
			}
		}

		return $candidates;
	}

	/**
	 * An address that has a url through an incoming letter of the batch keeps it; the other recipients get one
	 * through a grounding message of a mailbox of the user. The url carries no access token: the access comes
	 * from the mailbox, while the token belongs to the letter it was issued for.
	 *
	 * @param array<string, string> $recipientCandidates Raw address => normalized, with a photo, not employees.
	 * @param array<string, string> $batchUrls Normalized address => url through an incoming letter of the batch.
	 */
	private function appendRecipientAvatars(
		array &$avatarParams,
		array $messages,
		array $senderCandidates,
		array $recipientCandidates,
		array $batchUrls,
		array $settings,
	): void
	{
		$keysByEmail = [];
		foreach ($recipientCandidates as $key => $normalized)
		{
			if (isset($avatarParams[$key]) && empty($avatarParams[$key]['mailContact']['IS_EMPLOYEE']))
			{
				$keysByEmail[$normalized][$key] = $key;
			}
		}

		$knownWitnesses = [];
		foreach ($senderCandidates as $messageId => $candidate)
		{
			$normalized = $candidate['normalized'];
			$mailboxId = (int)$candidate['mailboxId'];
			if (!isset($batchUrls[$normalized]) || $mailboxId <= 0)
			{
				continue;
			}
			$keysByEmail[$normalized][$candidate['key']] = $candidate['key'];
			$knownWitnesses[$normalized][$mailboxId] = min(
				$knownWitnesses[$normalized][$mailboxId] ?? PHP_INT_MAX,
				(int)$messageId,
			);
		}

		$unresolved = [];
		foreach ($keysByEmail as $normalized => $keys)
		{
			if (isset($batchUrls[$normalized]))
			{
				$this->setAddressAvatar($avatarParams, $keys, $normalized, $batchUrls[$normalized], $settings);
			}
			else
			{
				$unresolved[] = $normalized;
			}
		}

		if ($unresolved === [] && $knownWitnesses === [])
		{
			return;
		}

		$preferredMailboxIds = [];
		foreach ($messages as $message)
		{
			$mailboxId = (int)($message['MAILBOX_ID'] ?? 0);
			if ($mailboxId > 0)
			{
				$preferredMailboxIds[$mailboxId] = $mailboxId;
			}
		}

		// The addresses of the batch letters go along so that their letters land in the index as grounding ones.
		try
		{
			$witnesses = $this->resolveRecipientWitnesses(
				array_values(array_unique(array_merge($unresolved, array_keys($knownWitnesses)))),
				array_values($preferredMailboxIds),
				$knownWitnesses,
			);
		}
		catch (\Throwable $exception)
		{
			// The index is a best-effort side effect of a read: its failure must not fail the list or the view.
			$this->logRecipientResolutionFailure($exception);

			return;
		}
		foreach ($unresolved as $normalized)
		{
			$messageId = (int)($witnesses[$normalized] ?? 0);
			if ($messageId <= 0)
			{
				continue;
			}
			$url = $this->createRecipientAvatarUrl($messageId, (int)($settings[$normalized]['REVISION'] ?? 0));
			$this->setAddressAvatar($avatarParams, $keysByEmail[$normalized], $normalized, $url, $settings);
		}
	}

	private function setAddressAvatar(
		array &$avatarParams,
		array $keys,
		string $normalized,
		string $url,
		array $settings,
	): void
	{
		$revision = (int)($settings[$normalized]['REVISION'] ?? 0);
		foreach ($keys as $key)
		{
			if (!isset($avatarParams[$key]))
			{
				continue;
			}
			$avatarParams[$key]['senderAvatarByAddress'] = [
				'SOURCE' => 'sender',
				'IMAGE_URL' => $url,
				'CACHE_IDENTITY' => hash('sha256', $normalized . "\0" . $revision),
			];
			$avatarParams[$key]['senderAvatarImageUrl'] = $url;
		}
	}

	/**
	 * @param string[] $emails
	 * @param int[] $preferredMailboxIds
	 * @param array<string, array<int, int>> $knownWitnesses
	 * @return array<string, int> Address => grounding message id.
	 */
	protected function resolveRecipientWitnesses(array $emails, array $preferredMailboxIds, array $knownWitnesses): array
	{
		$userId = (int)($this->currentUserId ?? Main\Engine\CurrentUser::get()->getId());
		$this->recipientResolver ??= new RecipientSenderAvatarResolver();

		return $this->recipientResolver->resolve($userId, $emails, $preferredMailboxIds, $knownWitnesses);
	}

	protected function logRecipientResolutionFailure(\Throwable $exception): void
	{
		Main\Application::getInstance()->getExceptionHandler()->writeToLog($exception);
	}

	private function collectSenderAvatarCandidates(array $messages): array
	{
		// Without candidates the whole shared photo drops out of the chain at once: no setting is read,
		// no protected url is built and the letter falls back to the personal contact and the initials.
		if (!Feature::isSenderAvatarAvailable())
		{
			return [];
		}

		$candidates = [];
		$normalizer = new EmailNormalizer();
		foreach ($messages as $message)
		{
			$messageId = (int)($message['ID'] ?? 0);
			if (
				$messageId <= 0
				|| empty($message['__access_level'])
			)
			{
				continue;
			}

			$email = self::getAvatarKeyByString((string)($message['FIELD_FROM'] ?? ''));
			// The image output reads the sender the same way; a letter from two addresses grounds no photo.
			$normalized = $email !== null ? SenderAddress::normalize((string)$message['FIELD_FROM']) : null;
			if (
				$normalized === null
				|| $normalized === $normalizer->normalize((string)($message['__email'] ?? ''))
			)
			{
				continue;
			}

			$candidates[$messageId] = [
				'key' => $email,
				'normalized' => $normalized,
				'mailboxId' => (int)($message['MAILBOX_ID'] ?? 0),
			];
		}

		return $candidates;
	}

	protected function fetchIncomingMessageIds(array $candidates): array
	{
		$mailboxIds = [];
		$messageIds = [];
		foreach ($candidates as $messageId => $candidate)
		{
			$mailboxId = (int)($candidate['mailboxId'] ?? 0);
			if ($mailboxId > 0)
			{
				$mailboxIds[$mailboxId] = $mailboxId;
				$messageIds[(int)$messageId] = (int)$messageId;
			}
		}
		if (empty($mailboxIds))
		{
			return [];
		}

		try
		{
			$directions = [];
			$mailboxIds = array_values($mailboxIds);
			$query = MailMessageUidTable::query()
				->registerRuntimeField(
					new Reference(
						'DIRECTORY',
						MailboxDirectoryTable::class,
						Join::on('this.MAILBOX_ID', 'ref.MAILBOX_ID')
							->whereColumn('this.DIR_MD5', 'ref.DIR_MD5'),
						['join_type' => Join::TYPE_INNER],
					),
				)
				->setSelect(['MESSAGE_ID', 'IS_OUTCOME' => 'DIRECTORY.IS_OUTCOME'])
				->addFilter('@MAILBOX_ID', $mailboxIds)
				->addFilter('@MESSAGE_ID', array_values($messageIds))
				->addFilter('=DELETE_TIME', 0)
			;
			QueryBuilder::addGenerationScope($query, $mailboxIds, '');
			QueryBuilder::addGenerationScope($query, $mailboxIds, 'DIRECTORY.');
			$rows = $query->exec();
			while ($row = $rows->fetch())
			{
				$messageId = (int)$row['MESSAGE_ID'];
				if ((int)$row['IS_OUTCOME'] === MailboxDirectoryTable::ACTIVE)
				{
					$directions[$messageId] = true;
				}
				elseif (!isset($directions[$messageId]))
				{
					$directions[$messageId] = false;
				}
			}
		}
		catch (\Throwable)
		{
			return [];
		}

		return array_keys(array_filter($directions, static fn(bool $isOutcome): bool => !$isOutcome));
	}

	/**
	 * @return array<string, string> Normalized address => url of its photo through an incoming letter of the batch.
	 */
	private function appendSenderAvatars(array &$avatarParams, array $candidates, ?array $settings = null): array
	{
		foreach ($candidates as $messageId => $candidate)
		{
			$key = $candidate['key'];
			if (!isset($avatarParams[$key]) || !empty($avatarParams[$key]['mailContact']['IS_EMPLOYEE']))
			{
				unset($candidates[$messageId]);
			}
		}
		if (empty($candidates))
		{
			return [];
		}

		$emails = array_values(array_unique(array_column($candidates, 'normalized')));
		$settings ??= $this->fetchSenderAvatarSettings($emails);
		$canManage = $this->canManageSenderAvatars();
		$urls = $this->createSenderAvatarUrls($candidates, $settings);
		foreach ($candidates as $messageId => $candidate)
		{
			$key = $candidate['key'];
			$setting = $settings[$candidate['normalized']] ?? [];
			$revision = (int)($setting['REVISION'] ?? 0);
			$hasAvatar = (int)($setting['RESOURCE_ID'] ?? 0) > 0;
			$url = $hasAvatar ? ($urls[$candidate['normalized']] ?? null) : null;
			$management = SenderAvatarViewModelBuilder::build(
				$messageId,
				$this->messageAccessToken,
				[
					'revision' => $revision,
					'hasAvatar' => $hasAvatar,
					'canManage' => $canManage,
				],
				$url,
			);
			$messageAvatar = [
				'IMAGE_URL' => $management['url'],
				'SOURCE' => $hasAvatar ? 'sender' : $avatarParams[$key]['SOURCE'],
				'MANAGEMENT' => $management,
			];
			if ($hasAvatar && !empty($management['url']))
			{
				$messageAvatar['CACHE_IDENTITY'] = hash('sha256', $candidate['normalized'] . "\0" . $revision);
				// The address keeps the url of its incoming letter, so the same person as a recipient of
				// another letter of the batch shows the photo through the letter that grants access to it.
				$avatarParams[$key]['senderAvatarImageUrl'] = $management['url'];
			}
			$avatarParams[$key]['senderAvatarByMessageId'][$messageId] = $messageAvatar;
		}

		return $urls;
	}

	/**
	 * One sender gets one representative message URL per batch. Access is checked for that message on
	 * every no-store request. The smallest ID makes the URL independent of row order; the list may reuse
	 * a decoded image under the sender and revision while an authorized row remains present.
	 *
	 * @return array<string, string>
	 */
	private function createSenderAvatarUrls(array $candidates, array $settings): array
	{
		$firstMessageIds = [];
		foreach ($candidates as $messageId => $candidate)
		{
			$email = $candidate['normalized'];
			$messageId = (int)$messageId;
			if (!isset($firstMessageIds[$email]) || $messageId < $firstMessageIds[$email])
			{
				$firstMessageIds[$email] = $messageId;
			}
		}

		$urls = [];
		foreach ($firstMessageIds as $email => $messageId)
		{
			$setting = $settings[$email] ?? [];
			if ((int)($setting['RESOURCE_ID'] ?? 0) > 0)
			{
				$urls[$email] = $this->createSenderAvatarUrl($messageId, (int)($setting['REVISION'] ?? 0));
			}
		}

		return $urls;
	}

	private function getEmailsNames($messages, $fieldList = false)
	{
		$emailNames = [];
		$seenHeaders = [];

		if($fieldList)
		{
			$messages = $fieldList;
		}

		foreach ($messages as $message)
		{
			foreach (['FIELD_FROM', 'FIELD_TO', 'FIELD_CC', 'FIELD_BCC'] as $field)
			{
				$header = (string)($message[$field] ?? '');
				if ($header === '')
				{
					continue;
				}

				$key = "\0" . $header;
				if (isset($seenHeaders[$key]))
				{
					continue;
				}
				$seenHeaders[$key] = true;

				foreach ($this->extractMailsNamesFrom($header) as $emailName)
				{
					$emailNames[] = $emailName;
				}
			}
		}
		$emailNames = $this->getBestNameChoices($emailNames);

		return $emailNames;
	}

	private function getBestNameChoices($emailNames)
	{
		$results = [];
		$bestNames = [];
		foreach ($emailNames as $index => $data)
		{
			if (!isset($bestNames[$data['email']]))
			{
				$bestNames[$data['email']] = $data['name'];
				$results[$data['email']] = [
					'email' => $data['email'],
					'name' => $data['name'],
				];
				continue;
			}
			$newName = $data['name'];
			$oldName = $bestNames[$data['email']];
			if (!$oldName || strcasecmp($oldName, $data['email']) === 0)
			{
				$bestNames[$data['email']] = $newName;
				$results[$data['email']] = [
					'email' => $data['email'],
					'name' => $newName,
				];
			}
		}

		return $results;
	}

	private function extractMailsNamesFrom($parsedListOfEmails)
	{
		$emailNames = [];

		if ($parsedListOfEmails)
		{
			foreach (Message::parseAddressList($parsedListOfEmails) as $mailCopy)
			{
				$address = new Main\Mail\Address(trim($mailCopy));
				if ($address->validate())
				{
					$name = \Bitrix\Mail\Message::stripQuotes($address->getName());
					$emailNames[] = [
						'email' => $address->getEmail(),
						'name' => $name ?: $address->getEmail(),
					];
				}
			}
		}
		return $emailNames;
	}

	private function fillFileIdColumn($mailContacts)
	{
		foreach ($mailContacts as $mail => $mailContact)
		{
			if (!empty($mailContacts[$mail]['AVATAR_ID']))
			{
				$mailContacts[$mail]['FILE_ID'] = $mailContacts[$mail]['AVATAR_ID'];
			}
		}
		return $mailContacts;
	}

	protected function fetchMailContacts(array $emails): array
	{
		if (empty($emails))
		{
			return [];
		}

		static $cachedContacts = [];

		// the book keeps an address in the lower case, a header may spell it otherwise
		$normalized = [];
		foreach ($emails as $email)
		{
			$normalized[$email] = MailContactTable::normalizeEmail((string)$email);
		}

		$newEmails = array_values(array_diff(array_unique($normalized), array_keys($cachedContacts)));

		if (!empty($newEmails))
		{
			$fetchedContacts = MailContactTable::getList(array(
				'runtime' => array(
					new Main\ORM\Fields\Relations\Reference(
						'USER',
						Main\UserTable::class,
						array(
							'=this.EMAIL' => 'ref.EMAIL',
							'=ref.ACTIVE' => new Main\DB\SqlExpression('?', 'Y'),
						)
					)
				),
				'select' => array(
					'NAME', 'EMAIL', 'ICON', 'FILE_ID',
					'AVATAR_ID' => 'USER.PERSONAL_PHOTO',
				),
				'filter' => array(
					'=USER_ID' => $this->currentUserId,
					'@EMAIL' => $newEmails,
				),
			))->fetchAll();

			foreach ($fetchedContacts as $contact)
			{
				$cachedContacts[MailContactTable::normalizeEmail((string)$contact['EMAIL'])] ??= $contact;
			}
		}

		$contacts = [];
		foreach ($normalized as $email => $key)
		{
			if (isset($cachedContacts[$key]))
			{
				$contacts[$email] = $cachedContacts[$key];
			}
		}

		return $contacts;
	}

	protected function fetchEmployeeAvatars(array $emails): ?array
	{
		if (empty($emails))
		{
			return [];
		}

		try
		{
			$employees = [];
			$normalizer = new EmailNormalizer();
			$users = $this->fetchUsersByEmails($emails);
			$userIds = [];
			foreach ($users as $user)
			{
				$userId = (int)($user['ID'] ?? 0);
				if ($userId > 0)
				{
					$userIds[$userId] = $userId;
				}
			}
			if (empty($userIds))
			{
				return [];
			}
			$employeeIds = ($this->filterActiveEmployeeIds)(array_values($userIds));
			if (!is_array($employeeIds))
			{
				return null;
			}
			$employeeIdSet = array_fill_keys(array_map('intval', $employeeIds), true);
			foreach ($users as $user)
			{
				if (!isset($employeeIdSet[(int)$user['ID']]))
				{
					continue;
				}
				$email = $normalizer->normalize((string)$user['EMAIL']);
				if ($email !== null)
				{
					$employees[$email] = ['AVATAR_ID' => (int)$user['PERSONAL_PHOTO']];
				}
			}

			return $employees;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	protected function fetchUsersByEmails(array $emails): array
	{
		return (new UserAddressLookup())->fetchActiveUsers($emails, ['ID', 'EMAIL', 'PERSONAL_PHOTO']);
	}

	protected function fetchSenderAvatarSettings(array $emails): array
	{
		if (empty($emails))
		{
			return [];
		}

		$settings = [];
		$rows = SenderAvatarTable::getList([
			'select' => ['EMAIL_NORMALIZED', 'RESOURCE_ID', 'REVISION'],
			'filter' => ['@EMAIL_NORMALIZED' => $emails],
		]);
		while ($row = $rows->fetch())
		{
			$settings[(string)$row['EMAIL_NORMALIZED']] = $row;
		}

		return $settings;
	}

	protected function canManageSenderAvatars(): bool
	{
		return MailAccess::hasCurrentUserAccessToSenderAvatarManagement();
	}

	/**
	 * The url of the photo of a recipient: the grounding message lies in a mailbox the user reads, so no access
	 * token of the current letter is attached.
	 */
	protected function createRecipientAvatarUrl(int $messageId, int $revision): string
	{
		return Main\Engine\UrlManager::getInstance()
			->create('mail.api.senderavatar.view', [
				'messageId' => $messageId,
				'revision' => $revision,
			])
			->getUri()
		;
	}

	protected function createSenderAvatarUrl(int $messageId, int $revision): string
	{
		$parameters = [
			'messageId' => $messageId,
			'revision' => $revision,
		];
		if ($this->messageAccessToken !== '')
		{
			$parameters['messageAccessToken'] = $this->messageAccessToken;
		}

		return Main\Engine\UrlManager::getInstance()
			->create('mail.api.senderavatar.view', $parameters)
			->getUri()
		;
	}
}

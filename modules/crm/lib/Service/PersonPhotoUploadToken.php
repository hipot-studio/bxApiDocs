<?php

namespace Bitrix\Crm\Service;

use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Crm\Service\Factory\Dynamic;
use Bitrix\Crm\Service\Operation\TransactionWrapper;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;

final class PersonPhotoUploadToken
{
	private const SALT = 'crm.person.photo.upload';
	private const TTL = 900;
	private readonly \Closure $clock;

	public function __construct(?callable $clock = null)
	{
		$this->clock = \Closure::fromCallable($clock ?? time(...));
	}

	/** The target is resolved by CRM, never taken from an upload request. */
	public function issue(array $target): Result
	{
		if (!$this->isCurrentTargetAllowed($target))
		{
			return $this->denied();
		}
		$data = $this->targetFields($target) + [
			'controlId' => 'crm-person-photo-' . bin2hex(random_bytes(16)),
			'draftKey' => $target['entityId'] === 0 ? bin2hex(random_bytes(16)) : '',
			'expiresAt' => ($this->clock)() + self::TTL,
			'session' => hash('sha256', bitrix_sessid()),
		];
		$token = (new Signer())->sign(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), self::SALT);

		return (new Result())->setData([
			'uploadToken' => $token,
			'context' => ['draftKey' => $data['draftKey']],
			'controlId' => $data['controlId'],
			'expiresAt' => $data['expiresAt'],
		]);
	}

	/** An omitted target is resolved only from the verified signature and current CRM state. */
	public function verify(string $token, array $context, array $target = []): Result
	{
		try
		{
			$encoded = (new Signer())->unsign($token, self::SALT);
			$data = json_decode(base64_decode($encoded, true) ?: '', true, 512, JSON_THROW_ON_ERROR);
		}
		catch (BadSignatureException|\JsonException)
		{
			return $this->denied();
		}
		if (
			!is_array($data)
			|| !is_int($data['expiresAt'] ?? null) || $data['expiresAt'] <= ($this->clock)()
			|| !is_string($data['session'] ?? null)
			|| !hash_equals(hash('sha256', bitrix_sessid()), $data['session'])
			|| !is_string($data['controlId'] ?? null)
			|| preg_match('/^crm-person-photo-[a-f0-9]{32}$/D', $data['controlId']) !== 1
			|| !is_string($data['draftKey'] ?? null)
			|| ($context['draftKey'] ?? '') !== $data['draftKey']
			|| !is_string($context['cid'] ?? null) || $context['cid'] === ''
			|| !$this->isCurrentTargetAllowed($data)
		)
		{
			return $this->denied();
		}
		if ($target !== [] && $this->targetFields($target) !== $this->targetFields($data))
		{
			return $this->denied();
		}
		if ($context['cid'] !== $data['controlId'])
		{
			return $this->denied();
		}

		return (new Result())->setData($data);
	}

	private function isCurrentTargetAllowed(array $target): bool
	{
		if (
			($target['fieldName'] ?? null) !== 'PHOTO'
			|| !is_int($target['userId'] ?? null) || $target['userId'] <= 0
			|| $target['userId'] !== (int)CurrentUser::get()->getId()
			|| !is_int($target['entityTypeId'] ?? null)
			|| !\CCrmOwnerType::isPossibleDynamicTypeId($target['entityTypeId'])
			|| !is_int($target['entityId'] ?? null) || $target['entityId'] < 0
			|| !is_int($target['categoryId'] ?? null) || $target['categoryId'] < 0
			|| !Application::getInstance()->getSession()->isAccessible()
			|| !TransactionWrapper::canRunPhotoRoot()
			|| !Loader::includeModule('disk')
		)
		{
			return false;
		}
		$factory = Container::getInstance()->getFactory($target['entityTypeId']);
		$type = TypeTable::getRow([
			'select' => ['IS_PERSON_ENABLED'], 'filter' => ['=ENTITY_TYPE_ID' => $target['entityTypeId']],
		]);
		if (
			!$factory instanceof Dynamic || !$factory->isPersonEnabled()
			|| !in_array($type['IS_PERSON_ENABLED'] ?? null, [true, 'Y'], true)
			|| $factory->getCategory($target['categoryId']) === null
		)
		{
			return false;
		}
		$permissions = Container::getInstance()->getUserPermissions($target['userId']);
		if ($target['entityId'] === 0)
		{
			return $permissions->entityType()->canAddItemsInCategory($target['entityTypeId'], $target['categoryId']);
		}
		$item = $factory->getItem($target['entityId']);

		return $item !== null && (int)$item->getCategoryId() === $target['categoryId']
			&& $permissions->item()->canReadItem($item) && $permissions->item()->canUpdateItem($item);
	}

	private function targetFields(array $target): array
	{
		return [
			'userId' => $target['userId'] ?? null,
			'fieldName' => $target['fieldName'] ?? null,
			'entityTypeId' => $target['entityTypeId'] ?? null,
			'entityId' => $target['entityId'] ?? null,
			'categoryId' => $target['categoryId'] ?? null,
		];
	}

	private function denied(): Result
	{
		return (new Result())->addError(new Error('PHOTO_FILE_NOT_ALLOWED', 'PHOTO_FILE_NOT_ALLOWED'));
	}
}

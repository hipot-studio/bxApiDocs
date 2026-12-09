<?php

namespace Bitrix\Main\Mail\Internal;

use Bitrix\Main\Application;
use Bitrix\Main\Config;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Mail\Address;
use Bitrix\Main\Security;
use Bitrix\Main\ORM\Fields;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\DeleteResult;
use Bitrix\Main\ORM\Data\UpdateResult;

/**
 * Class SenderTable
 * @package Bitrix\Main\Mail\Internal
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Sender_Query query()
 * @method static EO_Sender_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Sender_Result getById($id)
 * @method static EO_Sender_Result getList(array $parameters = [])
 * @method static EO_Sender_Entity getEntity()
 * @method static \Bitrix\Main\Mail\Internal\Sender createObject($setDefaultValues = true)
 * @method static \Bitrix\Main\Mail\Internal\EO_Sender_Collection createCollection()
 * @method static \Bitrix\Main\Mail\Internal\Sender wakeUpObject($row)
 * @method static \Bitrix\Main\Mail\Internal\EO_Sender_Collection wakeUpCollection($rows)
 */
class SenderTable extends DataManager
{
	public static function getTableName()
	{
		return 'b_main_mail_sender';
	}

	public static function add(array $data, ?string &$writtenGeneration = null)
	{
		$writtenGeneration = null;
		if (is_array($data['OPTIONS'] ?? null))
		{
			unset($data['OPTIONS']['smtpAuthState']);
		}
		if (is_array($data['OPTIONS'] ?? null) && !empty($data['OPTIONS']['smtp']))
		{
			$data['OPTIONS']['smtpGeneration'] = bin2hex(random_bytes(16));
		}
		$connection = Application::getConnection();
		$transaction = new SenderMutationTransaction($connection);
		try
		{
			$result = parent::add($data);
			if ($result->isSuccess())
			{
				$transaction->commit();
			}
			else
			{
				$transaction->rollback();
			}
		}
		catch (\Throwable $exception)
		{
			$transaction->rollback();
			throw $exception;
		}

		if ($result->isSuccess())
		{
			$writtenGeneration = $data['OPTIONS']['smtpGeneration'] ?? null;
			$senderId = (int)$result->getId();
			\Bitrix\Main\Mail\Sender::clearSenderCache($senderId, $data['EMAIL'] ?? null);
			\Bitrix\Main\Mail\Sender::clearIdentitySenderCache(
				$senderId,
				$data['PARENT_MODULE_ID'] ?? 'main',
				isset($data['PARENT_ID']) ? (int)$data['PARENT_ID'] : null,
			);
		}

		return $result;
	}

	public static function update(
		$primary,
		array $data,
		?string &$writtenGeneration = null,
		?array $expectedParent = null,
		?callable $beforeUpdate = null,
	)
	{
		$writtenGeneration = null;
		$withOptions = is_array($data['OPTIONS'] ?? null);
		$connection = Application::getConnection();
		$transaction = new SenderMutationTransaction($connection);
		try
		{
			$senderId = (int)(is_array($primary) ? ($primary['ID'] ?? 0) : $primary);
			$current = static::getCurrentRowForUpdate($connection, $senderId, $withOptions);
			if ($expectedParent !== null && (
				(int)$current['ID'] !== $senderId
				|| (is_string($current['PARENT_MODULE_ID']) ? $current['PARENT_MODULE_ID'] : '')
					!== $expectedParent['moduleId']
				|| $current['PARENT_ID'] !== $expectedParent['id']
			))
			{
				$transaction->rollback();
				return (new UpdateResult())->addError(new Error('Cannot save sender.', 'SENDER_RELATION_CHANGED'));
			}
			if ($beforeUpdate !== null && !$beforeUpdate($current))
			{
				$transaction->rollback();
				return (new UpdateResult())->addError(new Error('Cannot save sender.', 'LINKED_MAILBOX'));
			}
			if ($withOptions)
			{
				if (!empty($current['OPTIONS']['smtp']['encrypted']))
				{
					$transaction->rollback();
					return static::smtpWriteError('SMTP_UNAVAILABLE', 'MAIN_MAIL_SENDER_SMTP_UNAVAILABLE');
				}
				if (
					array_key_exists('smtpGeneration', $data['OPTIONS'])
					&& ($data['OPTIONS']['smtpGeneration'] !== ($current['OPTIONS']['smtpGeneration'] ?? null))
				)
				{
					$transaction->rollback();
					return static::smtpWriteError('SMTP_GENERATION_CHANGED', 'MAIN_MAIL_SENDER_SMTP_GENERATION_CHANGED');
				}
				$options = array_replace($current['OPTIONS'], $data['OPTIONS']);
				unset($options['smtpAuthState']);
				if (isset($current['OPTIONS']['smtpAuthState']))
				{
					$options['smtpAuthState'] = $current['OPTIONS']['smtpAuthState'];
				}
				if (
					array_key_exists('smtp', $data['OPTIONS'])
					&& !static::sameSmtpConfig($options['smtp'], $current['OPTIONS']['smtp'] ?? null)
				)
				{
					$options['smtpGeneration'] = bin2hex(random_bytes(16));
				}
				elseif (array_key_exists('smtpGeneration', $current['OPTIONS']))
				{
					$options['smtpGeneration'] = $current['OPTIONS']['smtpGeneration'];
				}
				else
				{
					unset($options['smtpGeneration']);
				}
				$data['OPTIONS'] = $options;
			}

			$result = parent::update($primary, $data);
			if ($result->isSuccess())
			{
				$writtenGeneration = $data['OPTIONS']['smtpGeneration'] ?? null;
				$transaction->commit();
			}
			else
			{
				$transaction->rollback();
			}
		}
		catch (\Throwable $exception)
		{
			$writtenGeneration = null;
			$transaction->rollback();
			throw $exception;
		}

		if ($result->isSuccess())
		{
			// the address of the record may change, so both the old and the new one lose their fallback cache
			\Bitrix\Main\Mail\Sender::clearSenderCache((int)$current['ID'], $current['EMAIL']);
			\Bitrix\Main\Mail\Sender::clearSenderCache((int)$current['ID'], $data['EMAIL'] ?? null);
			\Bitrix\Main\Mail\Sender::clearIdentitySenderCache(
				(int)$current['ID'],
				$current['PARENT_MODULE_ID'],
				$current['PARENT_ID'],
			);
			\Bitrix\Main\Mail\Sender::clearIdentitySenderCache(
				(int)$current['ID'],
				$data['PARENT_MODULE_ID'] ?? $current['PARENT_MODULE_ID'],
				array_key_exists('PARENT_ID', $data) ? (int)$data['PARENT_ID'] : $current['PARENT_ID'],
			);
		}

		return $result;
	}

	public static function delete($primary, ?array $expectedParent = null)
	{
		$connection = Application::getConnection();
		$transaction = new SenderMutationTransaction($connection);

		try
		{
			$senderId = (int)(is_array($primary) ? ($primary['ID'] ?? 0) : $primary);
			$current = static::getCurrentRowForUpdate($connection, $senderId);
			if ($expectedParent !== null)
			{
				if (
					(int)$current['ID'] !== $senderId
					|| (is_string($current['PARENT_MODULE_ID']) ? $current['PARENT_MODULE_ID'] : '')
						!== $expectedParent['moduleId']
					|| $current['PARENT_ID'] !== $expectedParent['id']
				)
				{
					$transaction->rollback();
					return (new DeleteResult())->addError(new Error('Cannot delete sender.', 'SENDER_RELATION_CHANGED'));
				}
			}
			$result = parent::delete($primary);
			if (!$result->isSuccess())
			{
				$transaction->rollback();
				return $result;
			}
			$transaction->commit();
		}
		catch (\Throwable $exception)
		{
			$transaction->rollback();
			throw $exception;
		}

		if ($result->isSuccess())
		{
			\Bitrix\Main\Mail\Sender::clearSenderCache((int)$current['ID'], $current['EMAIL']);
			\Bitrix\Main\Mail\Sender::clearIdentitySenderCache(
				(int)$current['ID'],
				$current['PARENT_MODULE_ID'],
				$current['PARENT_ID'],
			);
		}

		return $result;
	}

	private static function getCurrentRowForUpdate(
		\Bitrix\Main\DB\Connection $connection,
		int $senderId,
		bool $withOptions = false,
	): array
	{
		$select = 'ID, EMAIL, PARENT_MODULE_ID, PARENT_ID';
		if ($withOptions)
		{
			$select .= ', OPTIONS';
		}
		$row = $connection->query(
			"SELECT {$select} FROM b_main_mail_sender WHERE ID = {$senderId} FOR UPDATE"
		)->fetch();
		$options = [];
		if ($withOptions && is_string($row['OPTIONS'] ?? null))
		{
			$field = static::getEntity()->getField('OPTIONS');
			$value = $field->convertValueFromDb($row['OPTIONS']);
			foreach ($field->getFetchDataModifiers() as $modifier)
			{
				$value = $modifier($value);
			}
			$options = is_array($value) ? $value : [];
		}

		return [
			'ID' => $row['ID'] ?? 0,
			'EMAIL' => $row['EMAIL'] ?? null,
			'PARENT_MODULE_ID' => $row['PARENT_MODULE_ID'] ?? null,
			'PARENT_ID' => isset($row['PARENT_ID']) ? (int)$row['PARENT_ID'] : null,
			'OPTIONS' => $options,
		];
	}

	private static function sameSmtpConfig(mixed $left, mixed $right): bool
	{
		if (!is_array($left) || !is_array($right))
		{
			return $left === $right;
		}
		if (count($left) !== count($right))
		{
			return false;
		}
		foreach ($left as $key => $value)
		{
			if (!array_key_exists($key, $right) || !static::sameSmtpConfig($value, $right[$key]))
			{
				return false;
			}
		}

		return true;
	}

	private static function smtpWriteError(string $code, string $messageKey): UpdateResult
	{
		Loc::loadMessages(__FILE__);
		$result = new UpdateResult();
		$result->addError(new Error((string)Loc::getMessage($messageKey), $code));

		return $result;
	}

	public static function getObjectClass()
	{
		return Sender::class;
	}

	public static function getMap()
	{
		return [
			(new Fields\IntegerField("ID"))
				->configurePrimary(true)
				->configureAutocomplete(true)
				->configureTitle(Loc::getMessage("main_mail_sender_id_title")),

			(new Fields\StringField("EMAIL"))
				->configureRequired(true)
				->configureTitle(Loc::getMessage("main_mail_sender_email_title"))
				// the form of the stored address is a property of the field, so every write path of the
				// entity passes through it: add, addMulti, update and updateMulti alike
				->addSaveDataModifier(static function ($value)
					{
						return is_string($value) ? Address::normalizeEmail($value) : $value;
					}),

			(new Fields\StringField("NAME"))
				->configureTitle(Loc::getMessage("main_mail_sender_name_title")),

			(new Fields\IntegerField("USER_ID"))
				->configureAutocomplete(true)
				->configureTitle(Loc::getMessage("main_mail_sender_user_id_title")),

			(new Fields\BooleanField("IS_CONFIRMED"))
				->configureStorageValues("0", "1")
				->configureDefaultValue("0")
				->configureTitle(Loc::getMessage("main_mail_sender_is_confirmed_title")),

			(new Fields\BooleanField("IS_PUBLIC"))
				->configureStorageValues("0", "1")
				->configureDefaultValue("0")
				->configureTitle(Loc::getMessage("main_mail_sender_is_public_title")),

			(new Fields\ArrayField("OPTIONS"))
				->configureSerializationPhp()
				->configureRequired(false)
				->configureTitle(Loc::getMessage("main_mail_sender_options_title"))
				->addSaveDataModifier(function($value)
					{
						$value = unserialize($value, ['allowed_classes' => false]);
						if (!empty($value['smtp']['password']))
						{
							$value['smtp']['encrypted'] = false;

							$cryptoOptions = Config\Configuration::getValue('crypto');
							if (!empty($cryptoOptions['crypto_key']))
							{
								try
								{
									$cipher = new Security\Cipher();

									$value['smtp']['password'] = $cipher->encrypt(
										$value['smtp']['password'],
										$cryptoOptions['crypto_key']
									);
									$value['smtp']['encrypted'] = true;
								}
								catch (Security\SecurityException $e)
								{
								}
							}

							$value['smtp']['password'] = base64_encode($value['smtp']['password']);
						}

						return serialize($value);
					})
				->addFetchDataModifier(function($value)
				{
					if (!empty($value['smtp']['password']))
					{
						$value['smtp']['password'] = base64_decode($value['smtp']['password']);

						if (!empty($value['smtp']['encrypted']))
						{
							$cryptoOptions = Config\Configuration::getValue('crypto');
							if (!empty($cryptoOptions['crypto_key']))
							{
								try
								{
									$cipher = new Security\Cipher();

									$value['smtp']['password'] = $cipher->decrypt(
										$value['smtp']['password'],
										$cryptoOptions['crypto_key']
									);
									unset($value['smtp']['encrypted']);
								} catch (Security\SecurityException $e)
								{
								}
							}
						}
					}

					if (!empty($value['smtp']) && is_array($value['smtp']))
					{
						if (empty($value['smtp']['protocol']))
						{
							if (465 == ($value['smtp']['port'] ?? null))
							{
								$value['smtp']['protocol'] = 'smtps';
							} else if (587 == ($value['smtp']['port'] ?? null))
							{
								$value['smtp']['protocol'] = 'smtp';
							}
						}
					}

					return $value;
				}),
			(new Fields\StringField('PARENT_MODULE_ID'))
				->configureDefaultValue('main')
				->configureSize(50),
			(new Fields\IntegerField('PARENT_ID'))
				->configureNullable(),
		];
	}
}

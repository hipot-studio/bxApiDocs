<?php

IncludeModuleLangFile(__FILE__);

use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Voximplant as VI;
use Bitrix\Main\Localization\Loc;

class CVoxImplantEvent
{
	public static function OnBeforeUserAdd(&$arFields)
	{
		global $APPLICATION;
		$error = false;
		if(is_set($arFields, "WORK_PHONE"))
		{
			if ($arFields["WORK_PHONE"] <> '')
			{
				$arCorrectPhones["WORK_PHONE"] = CVoxImplantPhone::Normalize($arFields["WORK_PHONE"]);
				if (!$arCorrectPhones["WORK_PHONE"])
				{
					$APPLICATION->throwException(Loc::getMessage('ERROR_WORK_PHONE').' '.Loc::getMessage('ERROR_NUMBER'));
					$error = true;
				}
			}
			else
			{
				$arCorrectPhones["WORK_PHONE"] = '';
			}
		}
		if(is_set($arFields, "PERSONAL_PHONE"))
		{
			if ($arFields["PERSONAL_PHONE"] <> '')
			{
				$arCorrectPhones["PERSONAL_PHONE"] = CVoxImplantPhone::Normalize($arFields["PERSONAL_PHONE"]);
				if (!$arCorrectPhones["PERSONAL_PHONE"])
				{
					$APPLICATION->throwException(Loc::getMessage('ERROR_PERSONAL_PHONE').' '.Loc::getMessage('ERROR_NUMBER'));
					$error = true;
				}
			}
			else
			{
				$arCorrectPhones["PERSONAL_PHONE"] = '';
			}
		}
		if(is_set($arFields, "PERSONAL_MOBILE"))
		{
			if ($arFields["PERSONAL_MOBILE"] <> '')
			{
				$arCorrectPhones["PERSONAL_MOBILE"] = CVoxImplantPhone::Normalize($arFields["PERSONAL_MOBILE"]);
				if (!$arCorrectPhones["PERSONAL_MOBILE"])
				{
					$APPLICATION->throwException(Loc::getMessage('ERROR_PERSONAL_MOBILE').' '.Loc::getMessage('ERROR_NUMBER'));
					$error = true;
				}
			}
			else
			{
				$arCorrectPhones["PERSONAL_MOBILE"] = '';
			}
		}
		
		if(is_set($arFields, "UF_PHONE_INNER"))
		{
			if ($arFields["UF_PHONE_INNER"] <> '')
			{
				$innerPhone = static::checkInnerPhone((string)$arFields['UF_PHONE_INNER'], (int)($arFields['ID'] ?? 0));
				if ($innerPhone['error'] !== null)
				{
					$APPLICATION->throwException($innerPhone['error']);
					$error = true;
				}
				else
				{
					$arFields["UF_PHONE_INNER"] = $innerPhone['number'];
				}
			}
			$arCorrectPhones["UF_PHONE_INNER"] = '';
		}

		if ($error)
			return false;
	}

	public static function OnBeforeUserUpdate(&$arFields)
	{
		$error = false;
		if ($arFields["ID"] > 0)
		{
			// Skip query if user is being updated from imconnector module (Open Line)
			if (
				(isset($arFields['UF_CONNECTOR_MD5']) && !empty($arFields['UF_CONNECTOR_MD5']))
				|| (isset($arFields['EXTERNAL_AUTH_ID']) && $arFields['EXTERNAL_AUTH_ID'] == 'imconnector')
			)
			{
				return !$error;
			}

			foreach (['WORK_PHONE', 'PERSONAL_PHONE', 'PERSONAL_MOBILE'] as $phoneField)
			{
				if (isset($arFields[$phoneField]) && is_array($arFields[$phoneField]) && count($arFields[$phoneField]) === 1)
				{
					$phoneValue = reset($arFields[$phoneField]);
					if (is_string($phoneValue) && $phoneValue !== '')
					{
						$arFields[$phoneField] = $phoneValue;
					}
				}
			}

			$arPhones = Array();
			$arCorrectPhones = Array();
			$dbViPhone = VI\PhoneTable::getList(Array(
				'select' => Array('ID', 'PHONE_MNEMONIC', 'PHONE_NUMBER'),
				'filter' => Array('=USER_ID' => intval($arFields['ID']))
			));
			while ($phone = $dbViPhone->fetch())
			{
				if ($phone['PHONE_MNEMONIC'] <> '')
				{
					$arPhones[$phone['PHONE_MNEMONIC']] = $phone;
				}
			}
			/** @global \CMain $APPLICATION */
			global $APPLICATION;
			if(is_set($arFields, "WORK_PHONE"))
			{
				if ($arFields["WORK_PHONE"] <> '')
				{
					$arCorrectPhones["WORK_PHONE"] = is_array($arFields["WORK_PHONE"])
						? false
						: CVoxImplantPhone::Normalize($arFields["WORK_PHONE"]);
					if (!$arCorrectPhones["WORK_PHONE"])
					{
						$APPLICATION->throwException(Loc::getMessage('ERROR_WORK_PHONE').' '.Loc::getMessage('ERROR_NUMBER'));
						$error = true;
					}
				}
				else
				{
					$arCorrectPhones["WORK_PHONE"] = '';
				}
			}
			if(is_set($arFields, "PERSONAL_PHONE"))
			{
				if ($arFields["PERSONAL_PHONE"] <> '')
				{
					$arCorrectPhones["PERSONAL_PHONE"] = is_array($arFields["PERSONAL_PHONE"])
						? false
						: CVoxImplantPhone::Normalize($arFields["PERSONAL_PHONE"]);
					if (!$arCorrectPhones["PERSONAL_PHONE"])
					{
						$APPLICATION->throwException(Loc::getMessage('ERROR_PERSONAL_PHONE').' '.Loc::getMessage('ERROR_NUMBER'));
						$error = true;
					}
				}
				else
				{
					$arCorrectPhones["PERSONAL_PHONE"] = '';
				}
			}
			if(is_set($arFields, "PERSONAL_MOBILE"))
			{
				if ($arFields["PERSONAL_MOBILE"] <> '')
				{
					$arCorrectPhones["PERSONAL_MOBILE"] = is_array($arFields["PERSONAL_MOBILE"])
						? false
						: CVoxImplantPhone::Normalize($arFields["PERSONAL_MOBILE"]);
					if (!$arCorrectPhones["PERSONAL_MOBILE"])
					{
						$APPLICATION->throwException(Loc::getMessage('ERROR_PERSONAL_MOBILE').' '.Loc::getMessage('ERROR_NUMBER'));
						$error = true;
					}
				}
				else
				{
					$arCorrectPhones["PERSONAL_MOBILE"] = '';
				}
			}
			if(is_set($arFields, "UF_PHONE_INNER"))
			{
				if ($arFields["UF_PHONE_INNER"] <> '')
				{
					$innerPhone = static::checkInnerPhone((string)$arFields['UF_PHONE_INNER'], (int)$arFields['ID']);
					if ($innerPhone['error'] !== null)
					{
						$APPLICATION->throwException($innerPhone['error']);
						$error = true;
					}
					else
					{
						$arFields["UF_PHONE_INNER"] = $innerPhone['number'];
						$arCorrectPhones["UF_PHONE_INNER"] = $innerPhone['number'];
					}
				}
				else
				{
					$arCorrectPhones["UF_PHONE_INNER"] = '';
				}
			}

			if (($arFields["ACTIVE"] ?? null) === 'N' && CVoximplantUser::GetPhoneActive($arFields['ID']))
			{
				$viUser = new CVoximplantUser();
				$viUser->UpdateUserPassword($arFields['ID'], CVoxImplantUser::MODE_PHONE);
				$viUser->SetPhoneActive($arFields['ID'], false);
			}

			if (!$error)
			{
				foreach ($arCorrectPhones as $mnemonic => $phone)
				{
					if (isset($arPhones[$mnemonic]))
					{
						if ((string)$phone !== (string)$arPhones[$mnemonic]['PHONE_NUMBER'])
						{
							if ($phone == '')
							{
								$res = VI\PhoneTable::delete($arPhones[$mnemonic]['ID']);
								if (!$res->isSuccess())
								{
									$APPLICATION->throwException(implode('; ', $res->getErrorMessages()));
								}
							}
							else
							{
								$res = VI\PhoneTable::update($arPhones[$mnemonic]['ID'], Array('PHONE_NUMBER' => $phone));
								if (!$res->isSuccess())
								{
									$error = true;
								}
							}
						}
					}
					elseif ($phone <> '')
					{
						try {
							$res = VI\PhoneTable::add(Array('USER_ID' => (int)$arFields['ID'], 'PHONE_NUMBER' => $phone, 'PHONE_MNEMONIC' => $mnemonic));
							if (!$res->isSuccess())
							{
								$error = true;
							}
						}
						catch (SqlQueryException $exception) // todo: Replace with \Bitrix\Main\DB\DuplicateEntryException
						{
							// Ignoring key duplication
							if (!str_contains($exception->getMessage(), 'Duplicate entry'))
							{
								throw $exception;
							}
						}
					}
					if ($error)
					{
						$errDesc = '';
						if ($res instanceof \Bitrix\Main\ORM\Data\Result)
						{
							$errDesc .= implode(' ', $res->getErrorMessages());
						}
						else
						{
							switch ($mnemonic)
							{
								case 'PERSONAL_MOBILE':
									$errDesc = Loc::getMessage('ERROR_PERSONAL_MOBILE');
									break;
								case 'PERSONAL_PHONE':
									$errDesc = Loc::getMessage('ERROR_PERSONAL_PHONE');
									break;
								case 'WORK_PHONE':
									$errDesc = Loc::getMessage('ERROR_WORK_PHONE');
									break;
							}
						}
						$errDesc .= ' '.Loc::getMessage('ERROR_NUMBER');
						$APPLICATION->throwException($errDesc);
					}
				}
			}
		}

		return !$error;
	}

	/**
	 * @return array{number: string, error: ?string}
	 */
	protected static function checkInnerPhone(string $rawValue, int $userId): array
	{
		if ($rawValue === '')
		{
			return ['number' => '', 'error' => null];
		}

		$number = VI\Phone\InnerNumber::normalize($rawValue);

		if (!VI\Phone\InnerNumber::isValid($number))
		{
			return [
				'number' => $number,
				'error' => Loc::getMessage('ERROR_PHONE_INNER_3', ['#MAX_LENGTH#' => VI\Phone\InnerNumber::MAX_LENGTH]),
			];
		}

		$owner = static::findInnerNumberOwner($number);
		if ($owner && !($owner['ENTITY_TYPE'] === 'user' && (int)$owner['ENTITY_ID'] === $userId))
		{
			return ['number' => $number, 'error' => Loc::getMessage('ERROR_PHONE_INNER_IN_USAGE')];
		}

		return ['number' => $number, 'error' => null];
	}

	protected static function findInnerNumberOwner(string $number): ?array
	{
		return CVoxImplantIncoming::getByInternalPhoneNumber($number);
	}

	public static function OnAfterUserUpdate(&$fields)
	{
		if (!$fields['RESULT'])
		{
			return;
		}

		$userId = (int)$fields['ID'];
		if ($userId <= 0)
		{
			return;
		}

		if (isset($fields['ACTIVE']) && $fields['ACTIVE'] === 'N')
		{
			VI\Model\QueueUserTable::deleteByUserId($userId);
		}

		$nameFields = ['NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN', 'TITLE'];
		if (array_intersect(array_keys($fields), $nameFields))
		{
			VI\Agent\StatisticReindexer::scheduleForUser($userId);
		}
	}

	public static function OnUserDelete($ID)
	{
		VI\PhoneTable::deleteByUser($ID);

		global $USER_FIELD_MANAGER;

		if (CVoximplantUser::GetPhoneActive($ID))
		{
			$viUser = new CVoximplantUser();
			$viUser->UpdateUserPassword($ID, CVoxImplantUser::MODE_PHONE);
			$viUser->SetPhoneActive($ID, false);
		}
		$USER_FIELD_MANAGER->Update("USER", $ID, Array('UF_VI_PASSWORD' => '', 'UF_VI_PHONE_PASSWORD' => '', 'UF_VI_PHONE' => 'N'));
		VI\Model\QueueUserTable::deleteByUserId($ID);
	}

	public static function PullOnGetDependentModule()
	{
		return Array(
			'MODULE_ID' => "voximplant",
			'USE' => Array("PUBLIC_SECTION")
		);
	}

	public static function onGetNotifySchema()
	{
		return [
			"voximplant" => [
				"PRODUCT_SOURCE" => [
					"ID" => "telephony",
					"NAME" => Loc::getMessage('VI_PRODUCT_SOURCE_NAME'),
					"DESCRIPTION" => Loc::getMessage('VI_PRODUCT_SOURCE_DESCRIPTION'),
					"ICON" => ["TYPE" => "named", "VALUE" => "telephony"],
					"SORT" => 1300,
				],
				'NOTIFY' => [
					"notifications" => [
						"NAME" => Loc::getMessage('VI_EVENTS_NOTIFICATIONS'),
						"SITE" => "Y",
						"MAIL" => "Y",
						"XMPP" => "N",
						"PUSH" => "N",
						"DISABLED" => [],
					],
					"status_notifications" => [
						"NAME" => Loc::getMessage('VI_EVENTS_SIP_STATUS_NOTIFICATIONS_V3'),
						"SITE" => "Y",
						"MAIL" => "Y",
						"XMPP" => "N",
						"PUSH" => "N",
						"DISABLED" => [IM_NOTIFY_FEATURE_PUSH],
					],
				],
			],
		];
	}

}

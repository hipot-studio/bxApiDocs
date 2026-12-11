<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Tracking;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\Tracking\TrackingSettings;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingAccessDeniedException;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingPointInvalidException;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;

/**
 * The settings of the end-to-end analytics, kept in the options of crm the screens crm.tracking.settings and
 * crm.tracking.order write and legacy reads, with the defaults and in the format of legacy: the attribution window,
 * the window for the deals and the leads made outside the sites, the social networks by the referral domain and the
 * deal field of the remote orders.
 *
 * Unlike the screens, which write the whole form, a write takes the passed settings alone, and a wrong value is
 * refused rather than clamped or reset: a window out of 1…180, a field of the orders that is not a user field of
 * the deal of the type string or integer seen in the filter of the deals. Every value is checked before the first
 * option is written. An empty field of the orders resets it, so the channel Order is not set up.
 *
 * The scripts are rebuilt after the write as the screens rebuild them: on a change of the window or of the field
 * of the orders, never on the other two settings.
 *
 * @internal
 */
final class TrackingSettingsService
{
	public const CHANGE_ATTRIBUTION_WINDOW = 'attributionWindow';
	public const CHANGE_IS_OFFLINE_ATTRIBUTION_USED = 'isOfflineAttributionUsed';
	public const CHANGE_IS_SOCIAL_REF_DOMAIN_USED = 'isSocialRefDomainUsed';
	public const CHANGE_ORDER_FIELD_CODE = 'orderFieldCode';

	private const CHANGES = [
		self::CHANGE_ATTRIBUTION_WINDOW,
		self::CHANGE_IS_OFFLINE_ATTRIBUTION_USED,
		self::CHANGE_IS_SOCIAL_REF_DOMAIN_USED,
		self::CHANGE_ORDER_FIELD_CODE,
	];
	private const MODULE_ID = 'crm';
	private const OPTION_ATTRIBUTION_WINDOW = '~crm_tracking_attr_window';
	private const OPTION_OFFLINE_ATTRIBUTION = '~crm_tracking_attr_window_offline';
	private const OPTION_SOCIAL_REF_DOMAIN = '~crm_tracking_soc_ref_domain';
	private const OPTION_ORDER_FIELD = '~tracking_order_field';
	private const FLAG_OPTIONS = [
		self::CHANGE_IS_OFFLINE_ATTRIBUTION_USED => self::OPTION_OFFLINE_ATTRIBUTION,
		self::CHANGE_IS_SOCIAL_REF_DOMAIN_USED => self::OPTION_SOCIAL_REF_DOMAIN,
	];
	private const DEFAULT_ATTRIBUTION_WINDOW = 28;
	private const MIN_ATTRIBUTION_WINDOW = 1;
	private const MAX_ATTRIBUTION_WINDOW = 180;
	/** The types of the user fields crm.tracking.order offers. */
	private const ORDER_FIELD_TYPES = ['string', 'integer'];
	private const PATH_ATTRIBUTION_WINDOW = 'fields.attributionWindow';
	private const PATH_ORDER_FIELD = 'fields.orderFieldCode';

	/**
	 * @param Container|null $container null - the container of the moment of the write; the user fields of the
	 * deal come from its factory of the deals
	 */
	public function __construct(
		private readonly TrackingAccess $access = new TrackingAccess(),
		private readonly TrackingScriptRebuild $rebuild = new TrackingScriptRebuild(),
		private readonly ?Container $container = null,
	)
	{
	}

	/**
	 * @throws TrackingAccessDeniedException
	 */
	public function get(int $userId): TrackingSettings
	{
		$this->access->assertCanRead($userId);

		return self::read();
	}

	/**
	 * @param array<string, mixed> $changes the passed settings, keyed by the CHANGE_* constants; the rest is kept.
	 * The window is an int, the flags are bool, the field of the orders is a code, null or '' - no field
	 * @return TrackingSettings every setting after the write
	 * @throws TrackingAccessDeniedException
	 * @throws TrackingPointInvalidException a wrong window or field of the orders; nothing is written
	 * @throws ArgumentException a key out of the CHANGE_* constants, a flag that is not bool or a field of the
	 * orders that is not a string; nothing is written
	 */
	public function set(int $userId, array $changes): TrackingSettings
	{
		$this->access->assertCanModify($userId);

		$options = $this->toOptions($changes);
		if ($options === [])
		{
			return self::read();
		}

		$before = self::read();
		foreach ($options as $name => $value)
		{
			Option::set(self::MODULE_ID, $name, $value);
		}
		$after = self::read();
		$this->rebuild->afterSettingsChange(
			$after->attributionWindow !== $before->attributionWindow,
			$after->orderFieldCode !== $before->orderFieldCode,
		);

		return $after;
	}

	/**
	 * The written attribution window as legacy reads it, Tracking\Settings::getAttrWindow(): the scripts of the
	 * sites are to carry it.
	 */
	public static function readAttributionWindow(): int
	{
		return (int)Option::get(self::MODULE_ID, self::OPTION_ATTRIBUTION_WINDOW, self::DEFAULT_ATTRIBUTION_WINDOW);
	}

	/**
	 * The settings as legacy reads them: Tracking\Settings::getAttrWindow() and its neighbours,
	 * Tracking\Channel\Order::getDealField().
	 */
	private static function read(): TrackingSettings
	{
		return new TrackingSettings(
			self::readAttributionWindow(),
			Option::get(self::MODULE_ID, self::OPTION_OFFLINE_ATTRIBUTION, 'Y') === 'Y',
			Option::get(self::MODULE_ID, self::OPTION_SOCIAL_REF_DOMAIN, 'Y') === 'Y',
			(string)Option::get(self::MODULE_ID, self::OPTION_ORDER_FIELD) ?: null,
		);
	}

	/**
	 * @param array<string, mixed> $changes
	 * @return array<string, int|string> option => the value to write, for every passed setting
	 * @throws TrackingPointInvalidException
	 * @throws ArgumentException
	 */
	private function toOptions(array $changes): array
	{
		foreach (array_keys($changes) as $change)
		{
			if (!in_array($change, self::CHANGES, true))
			{
				throw new ArgumentException("{$change} is not a setting of the end-to-end analytics", (string)$change);
			}
		}

		$options = [];
		if (array_key_exists(self::CHANGE_ATTRIBUTION_WINDOW, $changes))
		{
			$options[self::OPTION_ATTRIBUTION_WINDOW] = self::toAttributionWindow(
				$changes[self::CHANGE_ATTRIBUTION_WINDOW],
			);
		}
		foreach (self::FLAG_OPTIONS as $change => $option)
		{
			if (array_key_exists($change, $changes))
			{
				$options[$option] = self::toFlag($change, $changes[$change]);
			}
		}
		if (array_key_exists(self::CHANGE_ORDER_FIELD_CODE, $changes))
		{
			$options[self::OPTION_ORDER_FIELD] = $this->toOrderFieldCode($changes[self::CHANGE_ORDER_FIELD_CODE]);
		}

		return $options;
	}

	/**
	 * @throws TrackingPointInvalidException not an int or out of 1…180
	 */
	private static function toAttributionWindow(mixed $window): int
	{
		if (!is_int($window) || $window < self::MIN_ATTRIBUTION_WINDOW || $window > self::MAX_ATTRIBUTION_WINDOW)
		{
			throw self::invalidAttributionWindow();
		}

		return $window;
	}

	/**
	 * @return string Y or N, as legacy writes the flags
	 * @throws ArgumentException
	 */
	private static function toFlag(string $change, mixed $flag): string
	{
		if (!is_bool($flag))
		{
			throw new ArgumentException("The setting {$change} is true or false", $change);
		}

		return $flag ? 'Y' : 'N';
	}

	/**
	 * @return string the code of the field; empty - no field
	 * @throws TrackingPointInvalidException
	 * @throws ArgumentException
	 */
	private function toOrderFieldCode(mixed $fieldCode): string
	{
		if ($fieldCode === null || $fieldCode === '')
		{
			return '';
		}
		if (!is_string($fieldCode))
		{
			throw new ArgumentException(
				'The field of the orders is the code of a user field of the deal, or null',
				self::CHANGE_ORDER_FIELD_CODE,
			);
		}

		$field = $this->getDealUserFields()[$fieldCode] ?? null;
		if ($field === null)
		{
			throw self::invalidOrderField('CRM_V2_TRACKING_SETTINGS_ORDER_FIELD_NOT_FOUND', $fieldCode);
		}
		if (!in_array($field['USER_TYPE_ID'] ?? null, self::ORDER_FIELD_TYPES, true))
		{
			throw self::invalidOrderField('CRM_V2_TRACKING_SETTINGS_ORDER_FIELD_TYPE_INVALID', $fieldCode);
		}
		if (($field['SHOW_FILTER'] ?? null) === 'N')
		{
			throw self::invalidOrderField('CRM_V2_TRACKING_SETTINGS_ORDER_FIELD_HIDDEN_FROM_FILTER', $fieldCode);
		}

		return $fieldCode;
	}

	/**
	 * @return array<string, array> FIELD_NAME => the user field, every user field of the deal whoever reads it
	 */
	private function getDealUserFields(): array
	{
		$container = $this->container ?? Container::getInstance();

		return $container->getFactory(\CCrmOwnerType::Deal)?->getUserFields() ?? [];
	}

	/**
	 * Created in this class, as every refusal of the settings: the phrase is looked up in the language file of the
	 * class that creates the exception.
	 */
	private static function invalidAttributionWindow(): TrackingPointInvalidException
	{
		return new TrackingPointInvalidException(
			self::PATH_ATTRIBUTION_WINDOW,
			'CRM_V2_TRACKING_SETTINGS_ATTRIBUTION_WINDOW_INVALID',
			['#MIN#' => self::MIN_ATTRIBUTION_WINDOW, '#MAX#' => self::MAX_ATTRIBUTION_WINDOW],
		);
	}

	/** Created in this class, see {@see self::invalidAttributionWindow()}. */
	private static function invalidOrderField(string $phraseCode, string $fieldCode): TrackingPointInvalidException
	{
		return new TrackingPointInvalidException(self::PATH_ORDER_FIELD, $phraseCode, ['#FIELD_CODE#' => $fieldCode]);
	}
}

<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Tracking;

use Bitrix\Crm\V2\Internal\Entity\Tracking\TrackingSite;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingAccessDeniedException;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingPointInvalidException;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingPointNotFoundException;
use Bitrix\Crm\V2\Internal\Repository\Tracking\SiteRepository;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Uri;

/**
 * The external sites of the end-to-end analytics: the sites the call tracker serves, with the numbers and the
 * emails it replaces on their pages.
 *
 * The input is read as the server of the editor crm.tracking.site reads it - the address split by Uri into the
 * host and the locator, a number up to 30 characters before trim, an email by check_email() after trim - but a
 * wrong value is refused rather than dropped, and nothing is written. The address is stricter than in the editor,
 * which takes an http(s) address with any host name and cuts a long one: its host in punycode is a host name, and
 * the address, the host in it, is at most 255 characters; the host is still kept as Uri gives it, not in punycode.
 * Unlike the editor, which writes the whole form, a change writes the passed fields alone; a new site is filled as
 * the form fills it. A new host or address makes the site not installed, as disconnecting it in the editor does,
 * but its numbers and emails stay.
 *
 * The call tracker is rebuilt after every write that succeeds, an unchanged one included, as the editor does.
 *
 * @internal
 */
final class SiteService
{
	public const CHANGE_ADDRESS = 'address';
	public const CHANGE_IS_ACTIVE = 'isActive';
	public const CHANGE_PHONES = 'phones';
	public const CHANGE_EMAILS = 'emails';
	public const CHANGE_REPLACE_TEXT = 'replaceText';
	public const CHANGE_ENRICH_TEXT = 'enrichText';
	public const CHANGE_RESOLVE_DUPLICATES = 'resolveDuplicates';

	private const ADDRESS_SCHEMES = ['http', 'https'];
	private const MAX_ADDRESS_LENGTH = 255;
	private const MAX_PHONE_LENGTH = 30;
	private const PATH_ADDRESS = 'fields.address';
	private const PATH_PHONES = 'fields.phones';
	private const PATH_EMAILS = 'fields.emails';
	private const FLAG_COLUMNS = [
		self::CHANGE_IS_ACTIVE => 'ACTIVE',
		self::CHANGE_REPLACE_TEXT => 'REPLACE_TEXT',
		self::CHANGE_ENRICH_TEXT => 'ENRICH_TEXT',
		self::CHANGE_RESOLVE_DUPLICATES => 'RESOLVE_DUPLICATES',
	];
	/** The site the form of the editor offers to save. */
	private const NEW_SITE_ROW = [
		'ACTIVE' => 'Y',
		'IS_INSTALLED' => 'N',
		'PHONES' => [],
		'EMAILS' => [],
		'REPLACE_TEXT' => 'Y',
		'ENRICH_TEXT' => 'Y',
		'RESOLVE_DUPLICATES' => 'Y',
	];

	public function __construct(
		private readonly TrackingAccess $access = new TrackingAccess(),
		private readonly SiteRepository $sites = new SiteRepository(),
		private readonly TrackingScriptRebuild $rebuild = new TrackingScriptRebuild(),
	)
	{
	}

	/**
	 * @return list<TrackingSite> the page of the sites, active or not, by ID
	 * @throws TrackingAccessDeniedException
	 */
	public function list(int $userId, int $limit, int $offset): array
	{
		$this->access->assertCanRead($userId);

		return $this->sites->list($limit, $offset);
	}

	/**
	 * @throws TrackingAccessDeniedException
	 * @throws TrackingPointNotFoundException
	 */
	public function get(int $userId, int $id): TrackingSite
	{
		$this->access->assertCanRead($userId);

		return $this->sites->get($id) ?? throw new TrackingPointNotFoundException($id);
	}

	/**
	 * @param array<string, mixed> $changes the passed values, keyed by the CHANGE_* constants; the address is
	 * required
	 * @throws TrackingAccessDeniedException
	 * @throws TrackingPointInvalidException
	 * @throws SystemException
	 */
	public function add(int $userId, array $changes): TrackingSite
	{
		$this->access->assertCanModify($userId);

		$row = $this->toRow($changes + [self::CHANGE_ADDRESS => ''], 0) + self::NEW_SITE_ROW;
		$siteId = $this->sites->add($row);
		$this->rebuild->afterSiteChange();

		return $this->sites->get($siteId) ?? throw new TrackingPointNotFoundException($siteId);
	}

	/**
	 * @param array<string, mixed> $changes the passed values, keyed by the CHANGE_* constants; the rest is kept
	 * @throws TrackingAccessDeniedException
	 * @throws TrackingPointNotFoundException
	 * @throws TrackingPointInvalidException
	 * @throws SystemException
	 */
	public function update(int $userId, int $id, array $changes): TrackingSite
	{
		$this->access->assertCanModify($userId);

		$site = $this->sites->get($id) ?? throw new TrackingPointNotFoundException($id);
		$row = $this->toRow($changes, $id);
		if (isset($row['HOST']) && ($row['HOST'] !== $site->host || $row['ADDRESS'] !== $site->address))
		{
			$row['IS_INSTALLED'] = 'N';
		}
		if ($row !== [])
		{
			$this->sites->update($id, $row);
		}
		$this->rebuild->afterSiteChange();

		return $this->sites->get($id) ?? throw new TrackingPointNotFoundException($id);
	}

	/**
	 * @throws TrackingAccessDeniedException
	 * @throws TrackingPointNotFoundException
	 * @throws SystemException
	 */
	public function delete(int $userId, int $id): void
	{
		$this->access->assertCanModify($userId);

		if (!$this->sites->delete($id))
		{
			throw new TrackingPointNotFoundException($id);
		}
		$this->rebuild->afterSiteChange();
	}

	/**
	 * @param array<string, mixed> $changes
	 * @return array<string, mixed> the columns of the passed values
	 * @throws TrackingPointInvalidException
	 */
	private function toRow(array $changes, int $siteId): array
	{
		$row = [];
		if (array_key_exists(self::CHANGE_ADDRESS, $changes))
		{
			$row += $this->toAddressColumns($changes[self::CHANGE_ADDRESS], $siteId);
		}
		if (array_key_exists(self::CHANGE_PHONES, $changes))
		{
			$row['PHONES'] = self::toPhones($changes[self::CHANGE_PHONES]);
		}
		if (array_key_exists(self::CHANGE_EMAILS, $changes))
		{
			$row['EMAILS'] = self::toEmails($changes[self::CHANGE_EMAILS]);
		}
		foreach (self::FLAG_COLUMNS as $change => $column)
		{
			if (array_key_exists($change, $changes))
			{
				$row[$column] = $changes[$change] ? 'Y' : 'N';
			}
		}

		return $row;
	}

	/**
	 * The length is that of the stored address in characters, the host in it; it is checked before the host name,
	 * so a huge host is not converted to punycode.
	 *
	 * @return array{HOST: string, ADDRESS: string} the host and the address without a fragment, as Uri splits them
	 * @throws TrackingPointInvalidException not an http(s) address with a host name, an address over 255 characters,
	 * or another site has the host
	 */
	private function toAddressColumns(mixed $address, int $siteId): array
	{
		$uri = new Uri(is_string($address) ? $address : '');
		$isHttp = in_array($uri->getScheme(), self::ADDRESS_SCHEMES, true);
		if ($isHttp && mb_strlen($uri->getLocator()) > self::MAX_ADDRESS_LENGTH)
		{
			throw new TrackingPointInvalidException(
				self::PATH_ADDRESS,
				'CRM_V2_TRACKING_SITE_ADDRESS_TOO_LONG',
				['#MAX#' => self::MAX_ADDRESS_LENGTH],
			);
		}
		if (!$isHttp || !self::hasHostName($uri))
		{
			throw new TrackingPointInvalidException(self::PATH_ADDRESS, 'CRM_V2_TRACKING_SITE_ADDRESS_WITHOUT_HOST');
		}
		$host = $uri->getHost();
		if ($this->sites->isHostTaken($host, $siteId))
		{
			throw new TrackingPointInvalidException(
				self::PATH_ADDRESS,
				'CRM_V2_TRACKING_SITE_HOST_TAKEN',
				['#HOST#' => $host],
			);
		}

		return ['HOST' => $host, 'ADDRESS' => $uri->getLocator()];
	}

	/**
	 * The host is checked in punycode on a copy: the conversion changes the host of the Uri, and the host is kept
	 * as the editor keeps it.
	 */
	private static function hasHostName(Uri $uri): bool
	{
		if ($uri->getHost() === '')
		{
			return false;
		}

		$asciiHost = (clone $uri)->convertToPunycode();

		return is_string($asciiHost) && filter_var($asciiHost, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
	}

	/**
	 * @return list<string> the numbers after trim; the length is counted before it, as the editor counts it
	 * @throws TrackingPointInvalidException
	 */
	private static function toPhones(mixed $phones): array
	{
		if (!is_array($phones))
		{
			throw self::invalidPhones();
		}

		$values = [];
		foreach ($phones as $phone)
		{
			if (!is_string($phone) || mb_strlen($phone) > self::MAX_PHONE_LENGTH)
			{
				throw self::invalidPhones();
			}

			$values[] = trim($phone);
		}

		return $values;
	}

	/**
	 * @return list<string> the emails after trim
	 * @throws TrackingPointInvalidException
	 */
	private static function toEmails(mixed $emails): array
	{
		if (!is_array($emails))
		{
			throw self::invalidEmails();
		}

		$values = [];
		foreach ($emails as $email)
		{
			$email = is_string($email) ? trim($email) : '';
			if (!\check_email($email))
			{
				throw self::invalidEmails();
			}

			$values[] = $email;
		}

		return $values;
	}

	/**
	 * Created in this class, as every refusal of the sites: the phrase is looked up in the language file of the
	 * class that creates the exception.
	 */
	private static function invalidPhones(): TrackingPointInvalidException
	{
		return new TrackingPointInvalidException(
			self::PATH_PHONES,
			'CRM_V2_TRACKING_SITE_PHONE_INVALID',
			['#MAX#' => self::MAX_PHONE_LENGTH],
		);
	}

	/** Created in this class, see {@see self::invalidPhones()}. */
	private static function invalidEmails(): TrackingPointInvalidException
	{
		return new TrackingPointInvalidException(self::PATH_EMAILS, 'CRM_V2_TRACKING_SITE_EMAIL_INVALID');
	}
}

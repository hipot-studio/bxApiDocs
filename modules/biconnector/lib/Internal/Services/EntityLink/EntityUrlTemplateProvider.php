<?php

namespace Bitrix\BIConnector\Internal\Services\EntityLink;

use Bitrix\BIConnector\DataSource\FieldEntity;
use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\SiteTable;

/**
 * Builds the card URL templates of the entities that BI renders as links.
 *
 * Templates come from the portal router, so the site folder, custom `path_to_*` options and workspace roots are kept.
 * The paths are those of the portal site and not of the site of the current hit, so the map does not change
 * from hit to hit on a box with several sites. The portal site is the first one made by the portal wizard,
 * the default site when there is none: on a box the default site may be a public one.
 * A template is a path from the portal root with the single `#ID#` placeholder; the host is added by Superset.
 * A template Superset would refuse is left out with its entity: one bad template must not cost the whole map.
 */
final class EntityUrlTemplateProvider
{
	private const DEFAULT_USER_PATH = 'company/personal/user/#USER_ID#/';
	private const PLACEHOLDER = '#ID#';
	private const PLACEHOLDER_PATTERN = '/#[A-Za-z0-9_]+#/';
	// The rules of the Superset side: a path from the portal root, nothing it would read as another host.
	private const URL_MAX_LENGTH = 2048;
	private const URL_FORBIDDEN_PATTERN = '/[\s\x00-\x1f\x7f\\\\]/u';

	/** @var \Closure(int): (string|null) */
	private readonly \Closure $templateResolver;
	/** @var \Closure(): bool */
	private readonly \Closure $crmAvailability;
	/** @var \Closure(int, string): (string|null) */
	private readonly \Closure $systemTypeTitleResolver;
	/** @var \Closure(): array */
	private readonly \Closure $portalSitesResolver;

	private ?Router $crmRouter = null;
	private ?array $portalSite = null;

	/**
	 * @param \Closure|null $templateResolver Takes a CRM entity type ID and returns the router template of its card
	 *     or null when the router has none.
	 * @param \Closure|null $crmAvailability Tells whether the crm module is available.
	 * @param \Closure|null $systemTypeTitleResolver Takes a CRM entity type ID and a language and returns the title
	 *     of a system smart process in it, null for any other type.
	 * @param \Closure|null $portalSitesResolver Returns the sites made by the portal wizard as rows with LID and DIR,
	 *     in a stable order.
	 */
	public function __construct(
		?\Closure $templateResolver = null,
		?\Closure $crmAvailability = null,
		?\Closure $systemTypeTitleResolver = null,
		?\Closure $portalSitesResolver = null,
	)
	{
		$this->templateResolver = $templateResolver ?? $this->resolveCrmTemplate(...);
		$this->crmAvailability = $crmAvailability ?? static fn(): bool => Loader::includeModule('crm');
		$this->systemTypeTitleResolver = $systemTypeTitleResolver ?? $this->resolveSystemTypeTitle(...);
		$this->portalSitesResolver = $portalSitesResolver ?? static fn(): array => \CUtil::getSitesByWizard('portal');
	}

	/**
	 * Returns the entity types with a title in the given language and a card URL template.
	 * A type whose template cannot be used is left out.
	 *
	 * @param string $languageId Language of the titles.
	 *
	 * @return array<string, array{title: string, url: string}>
	 */
	public function getEntities(string $languageId): array
	{
		$result = [];
		if (($this->crmAvailability)())
		{
			$staticTypes = [
				FieldEntity::DEAL => \CCrmOwnerType::Deal,
				FieldEntity::LEAD => \CCrmOwnerType::Lead,
				FieldEntity::CONTACT => \CCrmOwnerType::Contact,
				FieldEntity::COMPANY => \CCrmOwnerType::Company,
				FieldEntity::QUOTE => \CCrmOwnerType::Quote,
			];
			foreach ($staticTypes as $type => $entityTypeId)
			{
				$this->addEntity(
					$result,
					$type,
					$this->getStaticTitle($type, $languageId),
					($this->templateResolver)($entityTypeId),
				);
			}

			$dynamicTypes = TypeTable::getList([
				'select' => ['ENTITY_TYPE_ID', 'TITLE'],
				'order' => ['ENTITY_TYPE_ID' => 'ASC'],
			]);
			while ($dynamicType = $dynamicTypes->fetch())
			{
				$entityTypeId = (int)$dynamicType['ENTITY_TYPE_ID'];
				$this->addEntity(
					$result,
					FieldEntity::dynamic($entityTypeId),
					($this->systemTypeTitleResolver)($entityTypeId, $languageId) ?? (string)$dynamicType['TITLE'],
					($this->templateResolver)($entityTypeId),
				);
			}
		}

		$this->addEntity(
			$result,
			FieldEntity::USER,
			$this->getStaticTitle(FieldEntity::USER, $languageId),
			$this->getUserTemplate(),
		);

		return $result;
	}

	private function addEntity(array &$result, string $type, string $title, ?string $template): void
	{
		$url = $this->normalizeTemplate($template);
		if ($url === null)
		{
			return;
		}

		$result[$type] = [
			'title' => $title !== '' ? $title : $type,
			'url' => $url,
		];
	}

	private function normalizeTemplate(?string $template): ?string
	{
		if ($template === null || $template === '' || str_starts_with($template, '//'))
		{
			return null;
		}

		$parts = parse_url($template);
		if ($parts === false || isset($parts['scheme']) || isset($parts['host']))
		{
			return null;
		}

		if (preg_match_all(self::PLACEHOLDER_PATTERN, $template) !== 1)
		{
			return null;
		}

		$url = preg_replace(self::PLACEHOLDER_PATTERN, self::PLACEHOLDER, $template);

		return self::isAcceptedUrl($url) ? $url : null;
	}

	private static function isAcceptedUrl(string $url): bool
	{
		return
			str_starts_with($url, '/')
			&& !str_starts_with($url, '//')
			&& mb_strlen($url) <= self::URL_MAX_LENGTH
			// Invalid UTF-8 makes the match fail, and such a template is refused as well.
			&& preg_match(self::URL_FORBIDDEN_PATTERN, $url) === 0
			&& substr_count($url, self::PLACEHOLDER) === 1
		;
	}

	private function getStaticTitle(string $type, string $languageId): string
	{
		$code = match ($type)
		{
			FieldEntity::DEAL => 'BICONNECTOR_ENTITY_LINK_TITLE_DEAL',
			FieldEntity::LEAD => 'BICONNECTOR_ENTITY_LINK_TITLE_LEAD',
			FieldEntity::CONTACT => 'BICONNECTOR_ENTITY_LINK_TITLE_CONTACT',
			FieldEntity::COMPANY => 'BICONNECTOR_ENTITY_LINK_TITLE_COMPANY',
			FieldEntity::QUOTE => 'BICONNECTOR_ENTITY_LINK_TITLE_QUOTE',
			FieldEntity::USER => 'BICONNECTOR_ENTITY_LINK_TITLE_USER',
		};

		return (string)Loc::getMessage($code, null, $languageId);
	}

	/**
	 * System smart processes keep a service name in TITLE ("Smart Invoice"); the crm interface shows them
	 * under a localized one, taken here in the language of BI and not of the current hit.
	 */
	private function resolveSystemTypeTitle(int $entityTypeId, string $languageId): ?string
	{
		$code = match ($entityTypeId)
		{
			\CCrmOwnerType::SmartInvoice => 'CRM_OWNER_TYPE_INVOICE',
			\CCrmOwnerType::SmartDocument => 'CRM_OWNER_TYPE_SMART_DOCUMENT',
			\CCrmOwnerType::SmartB2eDocument => 'CRM_OWNER_TYPE_SMART_B2E_DOC',
			default => null,
		};
		if ($code === null)
		{
			return null;
		}

		$file = Loader::getLocal('modules/crm/classes/general/crm_owner_type.php');
		if ($file === false)
		{
			return null;
		}
		Loc::loadLanguageFile($file, $languageId);
		$title = (string)Loc::getMessage($code, null, $languageId);

		return $title !== '' ? $title : null;
	}

	/**
	 * Reads the option the way the crm router does, but for the portal site and its folder.
	 */
	private function getUserTemplate(): ?string
	{
		$site = $this->getPortalSite();

		return Option::get(
			'intranet',
			'path_user',
			$site['folder'] . self::DEFAULT_USER_PATH,
			$site['id'] ?? '',
		);
	}

	private function resolveCrmTemplate(int $entityTypeId): ?string
	{
		$router = $this->getCrmRouter();
		$legacyName = self::getLegacyCardName($entityTypeId);
		if ($legacyName !== null && !$router->isNewRoutingForDetailEnabled($entityTypeId))
		{
			return $this->getLegacyCrmTemplate($entityTypeId, $legacyName);
		}

		return $router->getItemDetailUrlCompatibleTemplate($entityTypeId);
	}

	/**
	 * The legacy cards are not routed: the router reads their `path_to_*` option for the site of the hit,
	 * and the default of the option is in the folder of that site.
	 * The option is read here the way the router does, but for the portal site and its folder.
	 */
	private function getLegacyCrmTemplate(int $entityTypeId, string $entityName): string
	{
		$page = \CCrmOwnerType::IsSliderEnabled($entityTypeId) ? 'details' : 'show';
		$site = $this->getPortalSite();

		return Option::get(
			'crm',
			"path_to_{$entityName}_{$page}",
			$site['folder'] . "crm/{$entityName}/{$page}/#{$entityName}_id#/",
			$site['id'] ?? '',
		);
	}

	/**
	 * Returns the name of a card taken from `path_to_<name>_details` or `path_to_<name>_show`, null for other cards.
	 */
	private static function getLegacyCardName(int $entityTypeId): ?string
	{
		return match ($entityTypeId)
		{
			\CCrmOwnerType::Deal => 'deal',
			\CCrmOwnerType::Lead => 'lead',
			\CCrmOwnerType::Contact => 'contact',
			\CCrmOwnerType::Company => 'company',
			default => null,
		};
	}

	/**
	 * A copy of the shared router: the site is pinned on the copy, and the router of the hit keeps its own.
	 */
	private function getCrmRouter(): Router
	{
		if ($this->crmRouter === null)
		{
			$this->crmRouter = clone Container::getInstance()->getRouter();
			$siteId = $this->getPortalSite()['id'];
			if ($siteId !== null)
			{
				$this->crmRouter->setSiteId($siteId);
			}
		}

		return $this->crmRouter;
	}

	/**
	 * @return array{id: string|null, folder: string}
	 */
	private function getPortalSite(): array
	{
		if ($this->portalSite === null)
		{
			$portalSite = (($this->portalSitesResolver)())[0] ?? null;
			if (is_array($portalSite) && (string)($portalSite['LID'] ?? '') !== '')
			{
				$siteId = (string)$portalSite['LID'];
				$folder = (string)($portalSite['DIR'] ?? '');
			}
			else
			{
				$site = SiteTable::getDefaultSite(['LID', 'DIR']);
				$siteId = $site?->getLid();
				$folder = (string)$site?->getDir();
			}

			$this->portalSite = [
				'id' => $siteId,
				'folder' => $folder !== '' ? rtrim($folder, '/') . '/' : '/',
			];
		}

		return $this->portalSite;
	}
}

<?php

namespace Bitrix\AiAssistant\Integrations\Rest\Marketplace;

use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpSourceType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpTransportType;
use Bitrix\AiAssistant\RemoteMcp\Model\McpServerTable;
use Bitrix\AiAssistant\RemoteMcp\Service\McpServerService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Event;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;
use Bitrix\Rest\AppTable;

Loc::loadMessages(__FILE__);

class AppConfiguration
{
	public const ENTITY_MCP_SERVER = 'AIASSISTANT_REMOTE_MCP_SERVER';
	public const MANIFEST_CODE_MCP_SERVER = 'aiassistant_remote_mcp_server';

	private static $entityList = [
		self::ENTITY_MCP_SERVER => 12000,
	];

	/**
	 * Get list of supported entities with priorities
	 */
	public static function getEntityList(): array
	{
		if (!Loader::includeModule('aiassistant'))
		{
			return [];
		}

		return static::$entityList;
	}

	public static function getManifestList(Event $event)
	{
		$manifestList = [];
		$manifestList[] = [
			'CODE' => self::MANIFEST_CODE_MCP_SERVER,
			'VERSION' => 1,
			'ACTIVE' => 'Y',
			'PLACEMENT' => [
				'aiassistant'
			],
			'USES' => [
				'app',
			],
			'TITLE' => Loc::getMessage('AIASSISTANT_CONFIGURATION_MANIFEST_REMOTE_MCP_TITLE'),
			'DESCRIPTION' => '',
			'COLOR' => '#ff799c',
			'DISABLE_CLEAR_FULL' => 'Y',
			'DISABLE_NEED_START_BTN' => 'Y',
			'ICON' => '/bitrix/images/crm/configuration/vertical-crm-icon.svg',
			'IMPORT_TITLE_PAGE' => Loc::getMessage('AIASSISTANT_CONFIGURATION_MANIFEST_REMOTE_MCP_TITLE'),
			'IMPORT_TITLE_BLOCK' => Loc::getMessage('AIASSISTANT_CONFIGURATION_MANIFEST_REMOTE_MCP_TITLE_BLOCK'),
			'IMPORT_DESCRIPTION_UPLOAD' => '',
			'IMPORT_DESCRIPTION_START' => '',
			'IMPORT_INSTALL_FINISH_TEXT' => '',
			'INSTALL_STEP' => Loc::getMessage('AIASSISTANT_CONFIGURATION_MANIFEST_REMOTE_MCP_TITLE_DESCRIPTION_UPLOAD'),
			'IMPORT_FINISH_DESCRIPTION' => Loc::getMessage('AIASSISTANT_CONFIGURATION_MANIFEST_REMOTE_MCP_TITLE_FINISH_DESCRIPTION'),
			'EXPORT_TITLE_PAGE' => '',
			'EXPORT_TITLE_BLOCK' => '',
			'EXPORT_ACTION_DESCRIPTION' => '',
		];
		return $manifestList;
	}

	public static function onEventExport(Event $event): ?array
	{
		$result = null;
		$code = $event->getParameter('CODE');
		$option = $event->getParameters();

		if (!isset(static::$entityList[$code]))
		{
			return null;
		}

		$step = $event->getParameter('STEP');
		$context = $event->getParameter('CONTEXT');

		switch ($code)
		{
			case self::ENTITY_MCP_SERVER:
				$result = self::exportMcpServer((int)$step, (array)$context, (array)$option);
				break;
		}

		return $result;
	}

	public static function onEventImport(Event $event): ?array
	{
		$result = null;
		$code = $event->getParameter('CODE');
		$params = $event->getParameters();

		if (!isset(static::$entityList[$code]))
		{
			return null;
		}

		switch ($code)
		{
			case self::ENTITY_MCP_SERVER:
				return static::importMcpServer((array)$params);
		}

		return $result;
	}

	public static function onAppDelete(array $restApp): void
	{
		if (empty($restApp['APP_ID']))
		{
			return;
		}

		$app = AppTable::getByClientId($restApp['APP_ID']);
		if (!isset($app['ID']))
		{
			return;
		}

		ServiceLocator::getInstance()
			->get(McpServerService::class)
			->deleteServersByAppId((int)$app['ID'])
		;
	}

	public static function onFinish(Event $event)
	{
		$result = [
			'CREATE_DOM_LIST' => [],
		];

		$manifestCode = $event->getParameter('MANIFEST_CODE');
		if ($manifestCode === self::MANIFEST_CODE_MCP_SERVER)
		{
			$result['CREATE_DOM_LIST'][] = [
				'TAG' => 'button',
				'DATA' => [
					'attrs' => [
						'type' => 'button',
						'class' => 'ui-btn ui-btn-lg ui-btn-success ui-btn-round',
						'onClick' => "BX.SidePanel.Instance.open('/bitrix/components/bitrix/aiassistant.remote.mcp.server.list/slider.php', { cacheable: false });"
					],
					'text' => Loc::getMessage('AIASSISTANT_CONFIGURATION_MANIFEST_REMOTE_MCP_FINISH_BTN'),
				],
			];
		}

		return !empty($result['CREATE_DOM_LIST']) ? $result : [];
	}

	private static function exportMcpServer(int $step, array $context, array $option): array
	{
		$result = [
			'FILE_NAME' => '',
			'CONTENT' => [],
			'NEXT' => false,
		];

		// Get active MCP servers
		$server = McpServerTable::getList([
			'order' => ['ID' => 'ASC'],
			'limit' => 1,
			'offset' => $step,
		]);

		if ($server = $server->fetch())
		{
			$result['FILE_NAME'] = 'mcp'.$step;
			$result['NEXT'] = $step;
			$result['CONTENT'] = static::convertServerToExportFormat($server, $step === 0);
		}

		return $result;
	}

	/**
	 * Import MCP servers
	 */
	private static function importMcpServer(array $params): ?array
	{
		if (!isset($params['CONTENT']['DATA']))
		{
			return null;
		}

		// Sanitize import data first
		$sanitizedItem = static::sanitizeImportData($params['CONTENT']['DATA']);

		// Validate import data
		$validationResult = static::validateImportData($sanitizedItem);
		if (!$validationResult['valid'])
		{
			return ['ERROR_MESSAGES' => [$validationResult['error']]];
		}

		// Check uniqueness
		$uniquenessResult = static::checkServerUniqueness($sanitizedItem);
		if (!$uniquenessResult['unique'])
		{
			return null;
		}

		// Create server DTO - normalize field names
		$normalizedItem = [
			'name' => $sanitizedItem['NAME'],
			'description' => $sanitizedItem['DESCRIPTION'] ?? null,
			'serverUrl' => $sanitizedItem['SERVER_URL'],
			'transportType' => $sanitizedItem['TRANSPORT_TYPE'],
			'authType' => $sanitizedItem['AUTH_TYPE'],
			'capabilities' => $sanitizedItem['CAPABILITIES'] ?? [],
			'isActive' => true,
			'sourceType' => McpSourceType::Common->value,
			'provider' => $sanitizedItem['PROVIDER'] ?? null,
			'iconUrl' => $sanitizedItem['ICON_URL'] ?? null,
			'createdBy' => (int)($params['USER_ID' ] ?? 0),
			'marketAppId' => (int)($params['APP_ID'] ?? 0),
		];

		$addResult = ServiceLocator::getInstance()
			->get(McpServerService::class)
			->createServer(
				serverDto: McpServerDto::createFromArray($normalizedItem)
			)
		;

		if (!$addResult->isSuccess())
		{
			return ['ERROR_MESSAGES' => $addResult->getErrorMessages()];
		}

		$result['OWNER'] = [
			'ENTITY_TYPE' => self::ENTITY_MCP_SERVER,
			'ENTITY_ID' => $addResult->getId(),
		];

		return $result;
	}

	private static function convertServerToExportFormat(array $server, bool $firstStep = false): array
	{
		return [
			'ID' => $server['ID'],
			'NAME' => $server['NAME'],
			'DESCRIPTION' => $server['DESCRIPTION'] ?? '',
			'SERVER_URL' => $server['SERVER_URL'],
			'TRANSPORT_TYPE' => $server['TRANSPORT_TYPE'],
			'AUTH_TYPE' => $server['AUTH_TYPE'],
			'CAPABILITIES' => $server['CAPABILITIES'] ?? [],
			'PROVIDER' => $server['PROVIDER'] ?? '',
			'ICON_URL' => $server['ICON_URL'] ?? '',
		];
	}

	private static function validateImportData(array $data): array
	{
		$requiredFields = ['NAME', 'SERVER_URL', 'TRANSPORT_TYPE', 'AUTH_TYPE'];

		foreach ($requiredFields as $field)
		{
			if (empty($data[$field]))
			{
				return [
					'valid' => false,
					'error' => sprintf('Required field %s is missing or empty', $field),
				];
			}
		}

		// Validate URL format
		if (!filter_var($data['SERVER_URL'], FILTER_VALIDATE_URL))
		{
			return [
				'valid' => false,
				'error' => 'Invalid server URL format',
			];
		}

		// Validate transport type
		if (!in_array($data['TRANSPORT_TYPE'], McpTransportType::getAll(), true))
		{
			return [
				'valid' => false,
				'error' => 'Invalid transport type',
			];
		}

		// Validate auth type
		if (!in_array($data['AUTH_TYPE'], McpAuthType::getAll(), true))
		{
			return [
				'valid' => false,
				'error' => 'Invalid authentication type',
			];
		}

		return ['valid' => true];
	}

	/**
	 * Check server uniqueness
	 */
	private static function checkServerUniqueness(array $data): array
	{
		$existingServer = McpServerTable::getList([
			'filter' => [
				'=SERVER_URL' => $data['SERVER_URL'],
			],
			'select' => ['ID'],
			'limit' => 1,
		])->fetch();

		if ($existingServer)
		{
			return [
				'unique' => false,
				'error' => sprintf('Server with URL "%s" already exists',
					$data['SERVER_URL']),
			];
		}

		return ['unique' => true];
	}

	/**
	 * Sanitize and clean import data
	 */
	private static function sanitizeImportData(array $data): array
	{
		$sanitized = [];

		// Clean HTML tags from text fields
		if (isset($data['NAME']))
		{
			$sanitized['NAME'] = strip_tags((string)$data['NAME']);
		}

		if (isset($data['DESCRIPTION']))
		{
			$sanitized['DESCRIPTION'] = strip_tags((string)$data['DESCRIPTION']);
		}

		// Validate and sanitize URL
		if (isset($data['SERVER_URL']))
		{
			$url = (string)$data['SERVER_URL'];

			// Check for local addresses (security check)
			$localhostPatterns = [
				'/^localhost/',
				'/^127\.0\.0\.1/',
				'/^192\.168\./',
				'/^10\./',
				'/^172\.(1[6-9]|2[0-9]|3[0-1])\./',
			];

			foreach ($localhostPatterns as $pattern)
			{
				if (preg_match($pattern, $url))
				{
					throw new \InvalidArgumentException('Local addresses are not allowed for security reasons');
				}
			}

			// Validate URL format
			if (!filter_var($url, FILTER_VALIDATE_URL))
			{
				throw new \InvalidArgumentException('Invalid URL format');
			}

			// Check HTTPS for OAuth
			if (isset($data['AUTH_TYPE']) && $data['AUTH_TYPE'] === McpAuthType::OAuth->value)
			{
				if (!preg_match('/^https:/i', $url))
				{
					throw new \InvalidArgumentException('OAuth authentication requires HTTPS');
				}
			}

			$sanitized['SERVER_URL'] = $url;
		}

		// Validate capabilities JSON
		if (isset($data['CAPABILITIES']) && !empty($data['CAPABILITIES']))
		{
			if (is_string($data['CAPABILITIES']))
			{
				$sanitized['CAPABILITIES'] = Json::decode($data['CAPABILITIES']);
			}
			else
			{
				$sanitized['CAPABILITIES'] = $data['CAPABILITIES'];
			}
		}
		else
		{
			$sanitized['CAPABILITIES'] = []; // Always set default
		}

		// Copy other fields
		$fieldsToCopy = ['TRANSPORT_TYPE', 'AUTH_TYPE', 'PROVIDER', 'ICON_URL'];
		foreach ($fieldsToCopy as $field)
		{
			if (isset($data[$field]))
			{
				$sanitized[$field] = $data[$field];
			}
		}

		return $sanitized;
	}
}

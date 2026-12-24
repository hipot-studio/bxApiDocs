<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Option\Service;

use Bitrix\AiAssistant\Config\Configuration;
use Bitrix\AiAssistant\Config\MartaRegistrationDefault;
use Bitrix\AiAssistant\Core\Service\Capability\SkillsResolver;
use Bitrix\AiAssistant\Exception\PathTraversalException;
use Bitrix\AiAssistant\Handler\RegisterMartaHandler;
use Bitrix\AiAssistant\Option\Dto\OptionDto;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\IO\Directory;
use Bitrix\Main\IO\Path;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Validation\ValidationException;
use Bitrix\Main\Validation\ValidationService;
use Bitrix\Main\Web\Json;
use CAgent;

class OptionService
{
	private const MODULE_ID = 'aiassistant';

	public function __construct(
		private readonly ValidationService $validator,
		private readonly Configuration $config,
	)
	{
	}

	public function getData(): OptionDto
	{
		return new OptionDto(
			martaIsActivate: $this->config->getValue('marta_is_activate') ?? 'N',
			serviceUrl: $this->config->getValue('service_url') ?? '',
			jwksUrl: $this->config->getValue('jwks_url') ?? '',
			shouldUseLog: $this->config->getValue('should_use_log') ?? 'N',
			logPath: $this->config->getValue('log_path') ?? '',
			shouldUseCache: $this->config->getValue('should_use_cache') ?? 'Y',
			bitrixMCPEnabled: $this->config->getValue('bitrix_mcp_enabled') ?? 'N',
			bitrixRemoteMCPEnabled: $this->config->getValue(RemoteMcpFeature::FEATURE_OPTION_NAME) ?? 'N',
			allowedSkillsJson: (string)Option::get(self::MODULE_ID, SkillsResolver::OPTION_NAME, ''),
		);
	}

	/**
	 * @throws ValidationException
	 * @throws PathTraversalException
	 */
	public function saveFromRequest(HttpRequest $request): OptionDto
	{
		$dto = $this->createDTOFromRequest($request);
		$this->validate($dto);
		$this->saveDtoToOption($dto);

		return $dto;
	}

	public function initializeMarta(): void
	{
		Option::set(
			self::MODULE_ID,
			MartaRegistrationDefault::OPTION_NAME,
			MartaRegistrationDefault::ENABLED_VALUE,
		);
		Option::set(self::MODULE_ID, 'marta_is_activate', 'Y');
		if ($this->registerMarta() === '')
		{
			CAgent::RemoveAgent(
				'Bitrix\AiAssistant\Handler\RegisterMartaHandler::registerMartaAgent();',
				self::MODULE_ID,
			);
		}
	}

	protected function registerMarta(): string
	{
		return RegisterMartaHandler::registerMartaAgent();
	}

	public function isMartaRegistrationEnabled(): bool
	{
		return Option::get(self::MODULE_ID, MartaRegistrationDefault::OPTION_NAME)
			=== MartaRegistrationDefault::ENABLED_VALUE;
	}

	private function createDTOFromRequest(HttpRequest $request): OptionDto
	{
		$shouldUseLog = $request->get('should_use_log') ?? 'N';
		if (empty($request->get('log_path')))
		{
			$shouldUseLog = 'N';
		}

		return new OptionDto(
			martaIsActivate: $request->get('marta_is_activate') ?? 'N',
			serviceUrl: (string)$request->get('service_url'),
			jwksUrl: (string)$request->get('jwks_url'),
			shouldUseLog: $shouldUseLog,
			logPath: (string)$request->get('log_path'),
			shouldUseCache: $request->get('should_use_cache') ?? 'N',
			bitrixMCPEnabled: $request->get('bitrix_mcp_enabled') ?? 'N',
			bitrixRemoteMCPEnabled: $request->get('bitrix_remote_mcp_enabled') ?? 'N',
			allowedSkillsJson: trim((string)$request->get('allowed_skills')),
		);
	}

	/**
	 * @throws ValidationException
	 * @throws PathTraversalException
	 */
	private function validate(OptionDto $dto): void
	{
		$validationResult = $this->validator->validate($dto);
		if (!$validationResult->isSuccess())
		{
			throw new ValidationException($validationResult->getErrors());
		}

		if ($dto->logPath)
		{
			$fullPath = Application::getDocumentRoot() . DIRECTORY_SEPARATOR . $dto->logPath;
			$dirPath = Path::getDirectory($fullPath);
			$baseDirNormalize = Path::normalize($dirPath);
			$documentRoot = Path::normalize(Application::getDocumentRoot());

			if (!$this->isPathWithinRoot($baseDirNormalize, $documentRoot))
			{
				throw new PathTraversalException('AIASSISTANT_OPTIONS_EXCEPTION_PATH_TRAVERSAL');
			}

			if (!Directory::isDirectoryExists($baseDirNormalize))
			{
				throw new PathTraversalException('AIASSISTANT_OPTIONS_EXCEPTION_DIR');
			}
		}

		$this->validateAllowedSkillsJson($dto->allowedSkillsJson);
	}

	private function isPathWithinRoot(string $path, string $root): bool
	{
		return $path === $root || str_starts_with($path, $root . DIRECTORY_SEPARATOR);
	}

	/**
	 * @throws ValidationException
	 */
	private function validateAllowedSkillsJson(string $json): void
	{
		if ($json === '')
		{
			return;
		}

		// The contract requires a JSON object at the root. `Json::decode()` collapses
		// both `{}` and `[]` to the same empty PHP array, so we discriminate by
		// checking the first non-whitespace character of the raw payload.
		$trimmed = ltrim($json);
		if ($trimmed === '' || $trimmed[0] !== '{')
		{
			throw new ValidationException([
				new Error(Loc::getMessage('AIASSISTANT_OPTIONS_ALLOWED_SKILLS_INVALID_JSON')),
			]);
		}

		try
		{
			$decoded = Json::decode($json);
		}
		catch (ArgumentException)
		{
			throw new ValidationException([
				new Error(Loc::getMessage('AIASSISTANT_OPTIONS_ALLOWED_SKILLS_INVALID_JSON')),
			]);
		}

		if (!is_array($decoded) || !$this->isValidSkillsTree($decoded))
		{
			throw new ValidationException([
				new Error(Loc::getMessage('AIASSISTANT_OPTIONS_ALLOWED_SKILLS_INVALID_STRUCTURE')),
			]);
		}
	}

	private function isValidSkillsTree(array $tree): bool
	{
		foreach ($tree as $id => $config)
		{
			if (!is_string($id) || $id === '')
			{
				return false;
			}
			if (!is_array($config) || $this->isList($config))
			{
				return false;
			}
			if (isset($config['skills']))
			{
				if (!is_array($config['skills']) || $this->isList($config['skills']))
				{
					return false;
				}
				if (!$this->isValidSkillsTree($config['skills']))
				{
					return false;
				}
			}
		}

		return true;
	}

	private function isList(array $array): bool
	{
		return $array !== [] && array_is_list($array);
	}

	private function saveDtoToOption(OptionDto $dto): void
	{
		Option::set(self::MODULE_ID, 'marta_is_activate', $dto->martaIsActivate);
		Option::set(self::MODULE_ID, 'service_url', $dto->serviceUrl);
		Option::set(self::MODULE_ID, 'jwks_url', $dto->jwksUrl);
		Option::set(self::MODULE_ID, 'should_use_log', $dto->shouldUseLog);
		Option::set(self::MODULE_ID, 'log_path', $dto->logPath);
		Option::set(self::MODULE_ID, 'should_use_cache', $dto->shouldUseCache);
		Option::set(self::MODULE_ID, 'bitrix_mcp_enabled', $dto->bitrixMCPEnabled);
		Option::set(self::MODULE_ID, RemoteMcpFeature::FEATURE_OPTION_NAME, $dto->bitrixRemoteMCPEnabled);
		Option::set(self::MODULE_ID, SkillsResolver::OPTION_NAME, $this->canonicalizeSkillsJson($dto->allowedSkillsJson));
	}

	private function canonicalizeSkillsJson(string $json): string
	{
		if ($json === '')
		{
			return '';
		}

		try
		{
			$decoded = Json::decode($json);
		}
		catch (ArgumentException)
		{
			return '';
		}

		if (!is_array($decoded))
		{
			return '';
		}

		$normalized = SkillsResolver::normalize($decoded);

		return (string)json_encode(
			SkillsResolver::toWireFormat($normalized),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
		);
	}
}

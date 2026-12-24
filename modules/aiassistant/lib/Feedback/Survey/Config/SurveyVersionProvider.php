<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Config;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

/**
 * The single entry point to the settings of the running survey.
 *
 * Returns a version only when the feature flag of the module is on and the configuration itself
 * declares an active version whose period covers the current moment; in every other case there is
 * no survey to show.
 */
final class SurveyVersionProvider
{
	private const CONFIG_OPTION_NAME = 'agent_feedback_survey_config';
	private const MODULE_NAME = 'aiassistant';

	private Feature $feature;

	/**
	 * @var array<string, mixed>|null
	 */
	private ?array $config;

	/**
	 * @param array<string, mixed>|null $config the raw configuration, read from the portal option
	 *                                          when not given
	 */
	public function __construct(?Feature $feature = null, ?array $config = null)
	{
		$this->feature = $feature ?? Feature::getInstance();
		$this->config = $config;
	}

	public function getActive(): ?SurveyVersion
	{
		if (!$this->feature->isAgentFeedbackSurveyEnabled())
		{
			return null;
		}

		$version = SurveyVersion::fromConfig($this->readConfig());

		if ($version === null || !$version->isActiveAt(new DateTime()))
		{
			return null;
		}

		return $version;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function readConfig(): array
	{
		if ($this->config !== null)
		{
			return $this->config;
		}

		$stored = (string)Option::get(self::MODULE_NAME, self::CONFIG_OPTION_NAME, '');
		if ($stored === '')
		{
			return [];
		}

		try
		{
			$decoded = Json::decode($stored);
		}
		catch (ArgumentException)
		{
			return [];
		}

		return is_array($decoded) ? $decoded : [];
	}
}

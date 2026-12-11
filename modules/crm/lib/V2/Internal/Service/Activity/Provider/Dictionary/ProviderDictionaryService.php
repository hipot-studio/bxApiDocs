<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Provider\Dictionary;

use Bitrix\Crm\V2\Internal\Service\Activity\Provider\ActivityProviderInterface;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\ProviderDescriptor;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\ProviderRegistry;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\ProviderRegistryInterface;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\TimelineParticipationInterface;
use Bitrix\Crm\V2\Public\Entity\Dictionary\ActivityProviderEntry;
use Bitrix\Crm\V2\Public\Entity\Dictionary\ActivityProviderTypeEntry;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use CCrmActivityDirection;
use ReflectionClass;

/**
 * Describes the providers of the registry for the dictionary of activity providers.
 *
 * THE REGISTRY OF THE HIT IS THE SOURCE. The composition is the one including the unavailable providers, in the
 * order of the registry - the built-in ones first, then whatever a module registered - without the members that
 * have no object. Provider objects are built by the registry and kept by it; this service keeps nothing, since
 * the names depend on the language asked for and the provider decides them on every reading.
 *
 * THE NAMES ARE READ IN THE LANGUAGE OF THE ANSWER. Providers read their phrases in the current language of the
 * localization, so that language is switched for the length of reading the names and put back afterwards.
 * A legacy class registers the phrases of its own file once, for no language in particular, and the first
 * lookup that reaches them in any language consumes that registration - a parent class reading them later in
 * another language finds nothing. The phrases of the class of a provider and of its parents are therefore
 * loaded in the language asked for before its names are read.
 *
 * A PROVIDER THAT CANNOT BE DESCRIBED IS LEFT OUT. When building its object or resolving its capabilities fails
 * with an ArgumentException, the failure is written to the log of the exception handler and the provider is
 * absent, as if it were not registered; the others are described as they would be without it. Any other
 * exception, and any exception of the provider reading its names, is not caught.
 *
 * @internal
 */
final class ProviderDictionaryService
{
	private const FALLBACK_LANGUAGE_ID = 'en';

	private readonly ProviderRegistryInterface&TimelineParticipationInterface $registry;

	/** @var array<string, array<string, true>> */
	private array $loadedPhraseFiles = [];

	public function __construct((ProviderRegistryInterface&TimelineParticipationInterface)|null $registry = null)
	{
		$this->registry = $registry ?? ServiceLocator::getInstance()->get(ProviderRegistry::SERVICE_CODE);
	}

	/**
	 * @return list<ActivityProviderEntry>
	 */
	public function getList(string $languageId): array
	{
		$languageId = self::normalizeLanguageId($languageId);

		$entries = [];
		foreach ($this->registry->getAll(true) as $descriptor)
		{
			if ($descriptor->isMembershipOnly())
			{
				continue;
			}

			$entry = $this->describe($descriptor, $languageId);
			if ($entry !== null)
			{
				$entries[] = $entry;
			}
		}

		return $entries;
	}

	/**
	 * The identifier is compared exactly; an identifier no described provider carries is null.
	 */
	public function getById(string $providerId, string $languageId): ?ActivityProviderEntry
	{
		$descriptor = $this->registry->getDescriptor($providerId, true);
		if ($descriptor === null || $descriptor->isMembershipOnly())
		{
			return null;
		}

		return $this->describe($descriptor, self::normalizeLanguageId($languageId));
	}

	private function describe(ProviderDescriptor $descriptor, string $languageId): ?ActivityProviderEntry
	{
		$providerId = $descriptor->getId();

		try
		{
			$provider = $this->registry->get($providerId, true);
			$capabilities = $this->getCapabilityCodes($descriptor);
		}
		catch (ArgumentException $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog(
				new ArgumentException(
					"The activity provider '{$providerId}' is left out of the dictionary: it could not be described",
					previous: $exception,
				),
			);

			return null;
		}

		if ($provider === null)
		{
			return null;
		}

		[$name, $types] = $this->readNames($descriptor, $provider, $languageId);

		return new ActivityProviderEntry(
			id: $providerId,
			name: $name,
			isAvailable: $descriptor->isAvailable(),
			isActive: $provider->isActive(),
			types: array_map(self::toTypeEntry(...), $types),
			defaultTypeId: $provider->getDefaultTypeId(),
			capabilities: $capabilities,
		);
	}

	/**
	 * @return list<string>
	 * @throws ArgumentException when the capabilities declared by the descriptor cannot be resolved.
	 */
	private function getCapabilityCodes(ProviderDescriptor $descriptor): array
	{
		$codes = [];
		foreach (CapabilityCode::cases() as $code)
		{
			if ($code->isAttributedTo($descriptor, $this->registry))
			{
				$codes[] = $code->value;
			}
		}

		return $codes;
	}

	/**
	 * @return array{0: string, 1: array}
	 */
	private function readNames(
		ProviderDescriptor $descriptor,
		ActivityProviderInterface $provider,
		string $languageId,
	): array
	{
		$previousLanguageId = Loc::getCurrentLang();

		try
		{
			Loc::setCurrentLang($languageId);
			$this->loadPhrases($descriptor->getClassName(), $languageId);

			return [$provider->getName(), $provider->getTypes()];
		}
		finally
		{
			Loc::setCurrentLang($previousLanguageId);
		}
	}

	private function loadPhrases(string $className, string $languageId): void
	{
		if (!class_exists($className))
		{
			return;
		}

		for ($class = new ReflectionClass($className); $class !== false; $class = $class->getParentClass())
		{
			$file = $class->getFileName();
			if ($file === false || isset($this->loadedPhraseFiles[$languageId][$file]))
			{
				continue;
			}

			Loc::loadLanguageFile($file, $languageId);
			$this->loadedPhraseFiles[$languageId][$file] = true;
		}
	}

	/**
	 * @param array{name?: string, providerTypeId?: string, directions?: array<int, string>} $type
	 */
	private static function toTypeEntry(array $type): ActivityProviderTypeEntry
	{
		$directions = [];
		foreach ($type['directions'] ?? [] as $direction => $name)
		{
			$key = match ($direction)
			{
				CCrmActivityDirection::Incoming => 'incoming',
				CCrmActivityDirection::Outgoing => 'outgoing',
				default => 'undefined',
			};

			$directions[$key] ??= (string)$name;
		}

		return new ActivityProviderTypeEntry(
			(string)($type['providerTypeId'] ?? ''),
			(string)($type['name'] ?? ''),
			$directions,
		);
	}

	private static function normalizeLanguageId(string $languageId): string
	{
		return preg_match('/^[a-z]{2}$/D', $languageId) === 1 ? $languageId : self::FALLBACK_LANGUAGE_ID;
	}
}

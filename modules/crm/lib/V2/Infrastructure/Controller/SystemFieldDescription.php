<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Controller;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldError;
use Bitrix\Crm\V2\Internal\Service\SystemField\Command\SaveDescriptionCommand;
use Bitrix\Crm\V2\Internal\Service\SystemField\DescriptionLanguagePanelData;
use Bitrix\Crm\V2\Internal\Service\SystemField\FieldDescriptionResolver;
use Bitrix\Crm\V2\Internal\Service\SystemField\Handler\SaveDescriptionCommandHandler;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\HtmlFilter;

/**
 * Writes the description of one system field - the text the form of its settings carries (API-21) - and
 * reads it back for the panel that edits every language of it: the texts alone for the form, and the
 * whole of what the panel is drawn from (API-40).
 *
 * Nothing about the description is decided here. The transport is parsed and the command of the write is
 * called; every refusal about the subject of the write - the stop list of the descriptions, the registry
 * of the fields, the length of the text - is made by the guard of the write (API-07) and travels as the
 * code of one {@see SystemFieldError}.
 *
 * Two answers are the controller's own, and neither of them is a second opinion about the write.
 *
 * The right of the administrator is asked before any action, so it is asked on any transport - the ajax
 * call of the form and a call made with the same name without one. It stands here rather than in front
 * of one action because the reading of the texts never reaches the guard of a write, and a gate
 * belonging to one action would leave the other one open.
 *
 * The shape of the code of a help article is checked here because a value that is not a code is refused
 * nowhere else: the handler keeps the article the field already has
 * ({@see SaveDescriptionCommandHandler}), so an administrator who typed an address instead of a code
 * would never learn that it was not taken.
 */
final class SystemFieldDescription extends Controller
{
	/** A value the form sent instead of the code of an article of the helpdesk. */
	public const ERROR_HELP_ARTICLE_CODE = 'HELP_ARTICLE_CODE_INVALID';

	/**
	 * The code of an article of the helpdesk is a number of it, and the column of the storage holds fifty
	 * characters. An address, a phrase or markup is not a value of the same kind: a consumer builds the
	 * link "read more" out of this one, so an arbitrary address in it would become an arbitrary link.
	 */
	private const HELP_ARTICLE_CODE_PATTERN = '/^\d{1,50}$/D';

	public function configureActions(): array
	{
		$configureActions = parent::configureActions();

		$configureActions['save'] = $this->internalActionConfiguration();
		$configureActions['getLanguagePanelData'] = $this->internalActionConfiguration();

		return $configureActions;
	}

	/**
	 * The gate every action of this controller stands behind. The filters are built anew for each of
	 * them: a filter is bound to the action it guards, and one instance shared by two would carry the
	 * binding of whichever was configured last.
	 *
	 * @return array<string, array<int, ActionFilter\Base>>
	 */
	private function internalActionConfiguration(): array
	{
		return [
			'+prefilters' => [
				new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
				// an internal setting of the field configurator: the controllers of crm are published to REST
				// as well, so an action left without a scope of its own is reachable by an application
				new ActionFilter\Scope(ActionFilter\Scope::NOT_REST),
			],
		];
	}

	/**
	 * $isEnabled carries no type declaration: a form-encoded request spells `false` as the string
	 * `'false'`, and a declared `bool` would read that as `true` - the switch of the item would be lost
	 * exactly where it was turned off. The same parameter arrives as a boolean of its own in a json
	 * payload, and both spellings are read by {@see self::readFlag()}.
	 *
	 * $isReset is the answer of the panel of all languages and carries no type declaration for the same
	 * reason. It is the reset of the hint on every language of the field, and it is a flag rather than a
	 * set of emptied texts: a client names the languages it was shown, while the panel is drawn on the
	 * active languages of the portal alone (API-40). A language switched off or hidden by the intranet
	 * keeps its row, and the chain of ALG-02 goes on handing that row to every reader - the card, the
	 * list, the tile - with no way left of taking it away through the interface.
	 *
	 * The reset leaves the item switched on: it takes the texts of the administrator away and not the
	 * setting itself, so a field reset here is described by the phrase of the product and is described
	 * again the moment somebody types into the very same item.
	 *
	 * The pipeline is no parameter of the request at all: the first iteration writes the level "all
	 * pipelines" and nothing else, and a value nobody sends cannot address the wrong one.
	 *
	 * @param array<string, mixed> $changedLanguages the changed languages only, `[<LID> => text]`; a
	 *        request that switched the item off carries them for nothing - such a write takes the
	 *        description of the field away in every language of it
	 * @return array{saved: string[], field: array{hint: string, data: array}}|null the languages the write
	 *         really stored, and the state of the field after it the way the card holds it
	 *         ({@see self::stateOfTheField()}). By the time the answer arrives the editor has already taken
	 *         the configurator and its markup away, so the form keeps the state for its next opening.
	 */
	public function saveAction(
		string $entityTypeName,
		string $fieldName,
		array $changedLanguages = [],
		?string $helpArticleCode = null,
		$isEnabled = true,
		$isReset = false,
	): ?array
	{
		$entityType = EntityType::fromName($entityTypeName);
		if ($entityType === null)
		{
			return $this->refuse(SystemFieldError::FIELD_UNKNOWN->toError());
		}

		if (!$this->isHelpArticleCode($helpArticleCode))
		{
			Loc::loadMessages(__FILE__);

			return $this->refuse(new Error(
				(string)Loc::getMessage('CRM_V2_SYSTEM_FIELD_DESCRIPTION_ERROR_HELP_ARTICLE_CODE'),
				self::ERROR_HELP_ARTICLE_CODE,
			));
		}

		// a switched off item is the removal of the description of the field and not a set of emptied
		// texts: the form names the language of the interface, and the languages it cannot name would
		// stay in the storage and go on being handed to every reader by the chain of ALG-02
		$isEnabled = $this->readFlag($isEnabled);
		// the reset of the panel is the same removal for the same reason, and the item stays switched on
		$isReset = $this->readFlag($isReset);

		$removeEveryLanguage = !$isEnabled || $isReset;

		$result = (new SaveDescriptionCommandHandler())(new SaveDescriptionCommand(
			$entityType,
			null,
			$fieldName,
			$removeEveryLanguage ? [] : $this->textsByLanguage($changedLanguages),
			// the link "read more" belongs to the description and goes with it: an empty string is how the
			// article is taken away, and a reset leaves no row for one to live in anyway
			$isReset ? '' : $helpArticleCode,
			removeEveryLanguage: $removeEveryLanguage,
		));

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [
			'saved' => (array)$result->getData()['savedLanguages'],
			'field' => $this->stateOfTheField($entityType, $fieldName),
		];
	}

	/**
	 * The description of the field after the write, in the shape the card is built with: the hint of the
	 * header of the field, encoded for its html mode
	 * ({@see \Bitrix\Crm\Service\EditorAdapter::prepareEntityFieldDescriptions()}), and the projection
	 * of the setting the form reads out of the data of the field
	 * ({@see \Bitrix\Crm\Service\EditorAdapter::prepareEntityFieldDescriptionConfigs()}).
	 *
	 * The form of the setting is built anew from the card on every opening, and a card the page was loaded
	 * with holds the description of that moment. The hint is the one a reader gets and not the text that was
	 * written: a field whose description was taken away falls back to the phrase of the product or to
	 * another language (ALG-02), and no client can tell which.
	 *
	 * @return array{hint: string, data: array<string, mixed>}
	 */
	private function stateOfTheField(EntityType $entityType, string $fieldName): array
	{
		$resolver = ServiceLocator::getInstance()->get(FieldDescriptionResolver::class);
		$languageId = Loc::getCurrentLang();

		$description = $resolver->getDescription($entityType, null, $fieldName, $languageId);
		$projections = $resolver->settingsProjections($entityType, [$fieldName], $languageId);

		return [
			'hint' => $description === null ? '' : HtmlFilter::encode($description->text),
			'data' => $projections[$fieldName] ?? [],
		];
	}

	/**
	 * Everything the panel of all languages is opened with (API-40): the active languages of the portal
	 * with the current one first, the texts of the administrator by language, the phrases the product
	 * ships, the code of the help article and the limit of the text.
	 *
	 * The panel is a slider and asks for this at the moment it opens, so nothing of it travels with the
	 * card (DTO-01). The right is the one of the write - the gate of the controller asks it before any
	 * action - and the transport is the one of the write as well: an internal call of the form, closed
	 * to REST.
	 *
	 * The refusals fall into the two groups {@see SystemFieldError::isPermissionRefusal()} tells apart,
	 * and a consumer acts on the group rather than on the code: the right of the administrator and the
	 * switch of the feature are about the user, while a field outside the dictionary or in the stop list
	 * of the descriptions is about the subject - the form offered a panel it should not have offered.
	 *
	 * $categoryId belongs to the request of the panel and addresses nothing here: a description is
	 * written for the level "all pipelines" alone (API-21), so a panel showing the rows of any other
	 * level would show rows that the very next write stores somewhere else.
	 *
	 * @return array{
	 *     languages: list<array{id: string, name: string, isBeta: bool, isCurrent: bool}>,
	 *     texts: array<string, string>,
	 *     defaultTexts: array<string, string>,
	 *     helpArticleCode: string|null,
	 *     maxLength: int,
	 * }|null
	 */
	public function getLanguagePanelDataAction(
		int $entityTypeId,
		string $fieldName,
		?int $categoryId = null,
	): ?array
	{
		$entityType = $this->entityTypeById($entityTypeId);
		if ($entityType === null)
		{
			return $this->refuse(SystemFieldError::FIELD_UNKNOWN->toError());
		}

		$result = (new DescriptionLanguagePanelData())->build($entityType, $fieldName);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData()[DescriptionLanguagePanelData::DATA_KEY_PANEL]->toArray();
	}

	/**
	 * The pipeline is not asked about here: the description writes the level "all pipelines" only. The
	 * guard of the write asks the same right once more, with the pipeline of the command, and the two
	 * answers cannot part while this one is the wider of them.
	 *
	 * The entity type is named by two spellings across the actions of this controller - the write takes
	 * the name of the type and the read of the panel takes its id - and the gate accepts both: a gate
	 * knowing one spelling would refuse every action speaking the other one as a field it cannot find.
	 */
	protected function processBeforeAction(Action $action): bool
	{
		if (!parent::processBeforeAction($action))
		{
			return false;
		}

		$entityType = $this->entityTypeOfRequest($action->getArguments());
		if ($entityType === null)
		{
			$this->addError(SystemFieldError::FIELD_UNKNOWN->toError());

			return false;
		}

		if (!Container::getInstance()->getUserPermissions()->isAdminForEntity($entityType->getId()))
		{
			$this->addError(SystemFieldError::PERMISSION_DENIED->toError());

			return false;
		}

		return true;
	}

	/**
	 * The entity type the request is about, by whichever of the two spellings it carries. The name wins
	 * when both are there: it is the spelling of the write, and a request sending the two apart is one
	 * the gate must not resolve into the wider of them.
	 *
	 * @param array<string, mixed> $arguments the parameters of the request, before they are bound
	 */
	private function entityTypeOfRequest(array $arguments): ?EntityType
	{
		$entityTypeName = (string)($arguments['entityTypeName'] ?? '');
		if ($entityTypeName !== '')
		{
			return EntityType::fromName($entityTypeName);
		}

		return $this->entityTypeById((int)($arguments['entityTypeId'] ?? 0));
	}

	/**
	 * The type is asked for validity first: the constructor refuses an identifier of no item type by
	 * throwing, and a refusal of the request is what the caller of this controller gets instead.
	 */
	private function entityTypeById(int $entityTypeId): ?EntityType
	{
		return EntityType::isValid($entityTypeId) ? EntityType::fromId($entityTypeId) : null;
	}

	/**
	 * `null` changes nothing and an empty string takes the article away - both are answers the form
	 * gives. Anything else has to be the code itself.
	 */
	private function isHelpArticleCode(?string $helpArticleCode): bool
	{
		if ($helpArticleCode === null || $helpArticleCode === '')
		{
			return true;
		}

		return preg_match(self::HELP_ARTICLE_CODE_PATTERN, $helpArticleCode) === 1;
	}

	/**
	 * The texts the command is given, raw: encoding them on the write would show them encoded in the list
	 * and on the tile of the kanban, where the surface encodes the value itself (ALG-20).
	 *
	 * A value that is not a scalar is left out instead of being cast - the language it names would
	 * otherwise be described by the word `Array`.
	 *
	 * Only the texts of a write that describes the field reach this method at all: a switched off item and
	 * a reset are both a removal of the whole description
	 * ({@see SaveDescriptionCommand::$removeEveryLanguage}), and the texts they happened to carry are not
	 * stored anywhere.
	 *
	 * @param array<string, mixed> $changedLanguages
	 * @return array<string, string>
	 */
	private function textsByLanguage(array $changedLanguages): array
	{
		$texts = [];
		foreach ($changedLanguages as $languageId => $text)
		{
			if (!is_scalar($text))
			{
				continue;
			}

			$texts[(string)$languageId] = (string)$text;
		}

		return $texts;
	}

	/**
	 * The flag in the shape it arrived in. A form-encoded request carries it as a string, and `'false'`
	 * is exactly the spelling a cast to `bool` reads as `true`.
	 */
	private function readFlag(mixed $value): bool
	{
		if (is_string($value))
		{
			return !in_array(mb_strtolower($value), ['', '0', 'false'], true);
		}

		return (bool)$value;
	}

	private function refuse(Error $error): ?array
	{
		$this->addError($error);

		return null;
	}
}

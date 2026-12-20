<?php

namespace Bitrix\Im\V2\Message\Send;

use Bitrix\Im\V2\Analytics\VoiceWidgetLabels;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Entity\User\User;
use Bitrix\Im\V2\Message\BlocksBuilder\BuilderService;
use Bitrix\Im\V2\Message\Contact\ChatTypePolicy;
use Bitrix\Im\V2\Message\Contact\ContactCardError;
use Bitrix\Im\V2\Message\Contact\ContactCardService;
use Bitrix\Im\V2\Message\MessageError;
use Bitrix\Im\V2\Message\Param\ParamError;
use Bitrix\Im\V2\Message\AiRequestTemplateType;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Im\V2\Message\Reply\ReplyValidator;
use Bitrix\Im\V2\Message\Sticker\PackType;
use Bitrix\Im\V2\Message\Sticker\StickerError;
use Bitrix\Im\V2\Message\Sticker\StickerService;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Im\V2\Result;
use Bitrix\Main\DI\ServiceLocator;
use CIMMessageParamAttach;

class FieldsValidationService
{
	private const FIELD_KEYS = [
		'ATTACH',
		'KEYBOARD',
		'MENU',
		'REPLY_ID',
		'PARAMS',
		'COPILOT',
		'STICKER_PARAMS',
		'AI_ASSISTANT',
		'BLOCK',
		'CONTACT',
	];

	private Chat $chat;
	private array $fields;
	private ?\CRestServer $server;

	public function __construct(Chat $chat ,array $fields, ?\CRestServer $server)
	{
		$this->chat = $chat;
		$this->fields = $fields;
		$this->server = $server;
	}

	public function prepareFields(
		?MessageCollection $forwardMessages,
	): Result
	{
		if ($this->isEmptyMessageWithForward($forwardMessages))
		{
			return (new Result())->setResult([]);
		}

		$result = $this->checkMessage();
		if(!$result->isSuccess())
		{
			return $result;
		}

		$this->fillChatData();
		$result = $this->checkContactCombination();
		if (!$result->isSuccess())
		{
			return $result;
		}

		foreach (self::FIELD_KEYS as $fieldKey)
		{
			$result = match ($fieldKey)
			{
				'ATTACH'=> $this->checkAttach(),
				'KEYBOARD'=> $this->checkKeyboard(),
				'MENU'=> $this->checkMenu(),
				'REPLY_ID'=> $this->checkReply(),
				'PARAMS'=> $this->checkParams(),
				'COPILOT' => $this->checkCopilot(),
				'STICKER_PARAMS' => $this->checkStickerParams(),
				'AI_ASSISTANT' => $this->checkAiAssistant(),
				'BLOCK' => $this->checkBlock(),
				'CONTACT' => $this->checkContact(),
			};

			if (!$result->isSuccess())
			{
				return $result;
			}
		}

		return $result->setResult($this->fields);
	}

	/**
	 * Copilot params of a message that does not go through prepareFields(): a message with files
	 * (im.disk.file.commit) carries them the same way a text message does.
	 */
	public function prepareCopilotParams(): array
	{
		$this->checkCopilot();

		return $this->fields['PARAMS'] ?? [];
	}

	private function checkContactCombination(): Result
	{
		$result = new Result();
		if (!isset($this->fields['CONTACT']))
		{
			return $result;
		}

		$hasExclusiveContent = isset($this->fields['ATTACH'])
			|| isset($this->fields['STICKER_PARAMS'])
			|| isset($this->fields['BLOCK'])
			|| ($this->fields['SYSTEM'] ?? 'N') === 'Y';

		return $hasExclusiveContent
			? $result->addError(new ContactCardError(ContactCardError::INVALID))
			: $result;
	}

	private function isEmptyMessageWithForward(?MessageCollection $forwardMessages): bool
	{
		if (isset($forwardMessages))
		{
			if (
				!isset($this->fields['MESSAGE'])
				&& !isset($this->fields['ATTACH'])
				&& !isset($this->fields['STICKER_PARAMS'])
				&& !isset($this->fields['BLOCK'])
				&& !isset($this->fields['CONTACT'])
			)
			{
				return true;
			}
		}

		return false;
	}

	private function checkCopilot(): Result
	{
		$result = new Result();

		if (isset($this->fields['COPILOT']) && is_array($this->fields['COPILOT']))
		{
			foreach ($this->fields['COPILOT'] as $key => $item)
			{
				if ($key === 'promptCode' && is_string($item))
				{
					$this->fields['PARAMS'][Params::COPILOT_PROMPT_CODE] = $item;
				}

				if ($key === 'reasoning')
				{
					$this->fields['PARAMS'][Params::COPILOT_REASONING] = $item === 'Y' ? 'Y' : 'N';
				}

				if ($key === 'research' && Features::get()->isBitrixGptResearchAvailable)
				{
					$this->fields['PARAMS'][Params::COPILOT_RESEARCH] = $item === 'Y' ? 'Y' : 'N';
				}

				if ($key === 'agentMode')
				{
					$this->fields['PARAMS'][Params::COPILOT_AGENT_MODE] = $item === 'Y' ? 'Y' : 'N';
				}

				if ($key === 'forceSearch' && Features::get()->isCopilotForceSearchAvailable)
				{
					$this->fields['PARAMS'][Params::COPILOT_FORCE_SEARCH] = $item === 'Y' ? 'Y' : 'N';
				}

				if ($key === 'pageContext' && is_array($item))
				{
					$this->fields['PARAMS'][Params::COPILOT_PAGE_CONTEXT] = $item;
				}

				if ($key === 'analytics' && $this->chat instanceof Chat\CopilotChat)
				{
					$labels = VoiceWidgetLabels::fromArray($item);
					if ($labels !== null)
					{
						$this->fields['PARAMS'][Params::COPILOT_ANALYTICS] = $labels->toArray();
					}
				}
			}

			$this->fillMcpAuths($this->fields['COPILOT']);
			$this->fillAiRequestTemplate($this->fields['COPILOT']);
		}

		return $result;
	}

	/**
	 * The MCP connections chosen for the request.
	 *
	 * The set is read before the scalar and wins over it: both keys may arrive together while the
	 * clients are being updated, and only the set describes the whole choice. A set of exactly one
	 * connection is repeated into the scalar for an assistant that cannot read the set yet.
	 *
	 * An empty set is not recorded at all: for the reader the mere presence of the set turns off
	 * the scalar branch, so an empty set would mute the choice of an older client. A set that does
	 * not pass the check is dropped the same way and does not break sending: the field is open both
	 * over REST and from the bot controller, so its values are not trusted.
	 *
	 * Without multi-select only the scalar of the first connection is recorded, as before the set
	 * appeared: the set reaches the bot as a list of strings, and an assistant that reads the set
	 * strictly refuses it, while the scalar is read by every assistant version.
	 */
	private function fillMcpAuths(array $copilot): void
	{
		if (!Features::get()->aiAssistantMcpSelectorAvailable)
		{
			return;
		}

		if (array_key_exists('mcpAuthIds', $copilot))
		{
			$authIds = CopilotMcpAuthIds::normalize($copilot['mcpAuthIds']);
			if (empty($authIds))
			{
				return;
			}

			if (!Features::get()->aiAssistantMcpMultiSelectAvailable)
			{
				$this->fields['PARAMS'][Params::COPILOT_MCP_AUTH_ID] = $authIds[0];

				return;
			}

			$this->fields['PARAMS'][Params::COPILOT_MCP_AUTH_IDS] = $authIds;
			if (count($authIds) === 1)
			{
				$this->fields['PARAMS'][Params::COPILOT_MCP_AUTH_ID] = $authIds[0];
			}

			return;
		}

		$authId = $copilot['mcpAuthId'] ?? null;
		if (is_numeric($authId) && (int)$authId > 0)
		{
			$this->fields['PARAMS'][Params::COPILOT_MCP_AUTH_ID] = (int)$authId;
		}
	}

	/**
	 * Пометка происхождения запроса: какая запись библиотеки сценариев его породила.
	 *
	 * Рядом с годной тройкой записывается раздел запуска, см. fillAiRequestTemplateSection.
	 *
	 * Три значения принимаются только полным набором: неполный набор не записывается вовсе, потому
	 * что помощнику он бесполезен — по одному лишь ключу записи нельзя отличить устаревший запуск
	 * от свежего. Смысловой проверки здесь нет: существует ли запись, чья она и та ли это версия,
	 * знает только сторона AI, а поле отправки доступно и по REST, и из бот-контроллера.
	 */
	private function fillAiRequestTemplate(array $copilot): void
	{
		$id = $copilot['aiRequestTemplateId'] ?? null;
		$type = $copilot['aiRequestTemplateType'] ?? null;
		$version = $copilot['aiRequestTemplateVersion'] ?? null;

		// the flag is asked after the fields: every copilot message goes through here, and building
		// the whole feature set for a message without a launch mark is work for nothing
		if (!is_string($id) || trim($id) === '')
		{
			return;
		}

		if (!Features::get()->isAiRequestTemplatesAvailable)
		{
			return;
		}

		if (!in_array($type, AiRequestTemplateType::values(), true))
		{
			return;
		}

		if (!is_numeric($version) || (int)$version <= 0 || (float)$version !== (float)(int)$version)
		{
			return;
		}

		$this->fields['PARAMS'][Params::AI_REQUEST_TEMPLATE_ID] = trim($id);
		$this->fields['PARAMS'][Params::AI_REQUEST_TEMPLATE_TYPE] = $type;
		$this->fields['PARAMS'][Params::AI_REQUEST_TEMPLATE_VERSION] = (int)$version;

		$this->fillAiRequestTemplateSection($copilot);
	}

	/**
	 * Раздел библиотеки сценариев, из которого запустили запрос: пишется только рядом с годной
	 * пометкой происхождения и только если годен по форме сам.
	 *
	 * Форма — та же, что у ключа записи в разборе стороны AI, чтобы годное на одной стороне было
	 * годным и на другой. Проверка строже, чем у соседнего ключа записи, сознательно: ключ всё
	 * равно проходит строгий разбор на стороне AI и неузнанный отбрасывает всю пометку, а раздел
	 * там необязателен — негодное значение прошло бы молча и осело в аналитике. Негодный раздел
	 * отбрасывается в одиночку и пометку происхождения не роняет.
	 */
	private function fillAiRequestTemplateSection(array $copilot): void
	{
		$section = $copilot['aiRequestTemplateSection'] ?? null;

		if (!is_string($section) || !preg_match('/^[A-Za-z0-9_-]{1,100}\z/', $section))
		{
			return;
		}

		$this->fields['PARAMS'][Params::AI_REQUEST_TEMPLATE_SECTION] = $section;
	}

	private function checkMessage(): Result
	{
		$result = new Result();
		if(isset($this->fields['MESSAGE']))
		{
			if (!is_string($this->fields['MESSAGE']))
			{
				return $result->addError(new MessageError(MessageError::EMPTY_MESSAGE,'Wrong message type'));
			}

			$this->fields['MESSAGE'] = trim($this->fields['MESSAGE']);

			if (
				$this->fields['MESSAGE'] === ''
				&& empty($this->fields['ATTACH'])
				&& !isset($this->fields['CONTACT'])
			)
			{
				return $result->addError(new MessageError(
					MessageError::EMPTY_MESSAGE,
					"Message can't be empty",
				));
			}
		}
		elseif (isset($this->fields['STICKER_PARAMS']))
		{
			return $result;
		}
		elseif (isset($this->fields['BLOCK']))
		{
			return $result;
		}
		elseif (isset($this->fields['CONTACT']))
		{
			return $result;
		}
		elseif (!isset($this->fields['ATTACH']))
		{
			return $result->addError(new MessageError(MessageError::EMPTY_MESSAGE,"Message can't be empty"));
		}

		return $result;
	}

	private function fillChatData(): void
	{
		$userId = $this->chat->getContext()->getUserId();

		if ($this->chat->getType() === Chat::IM_TYPE_PRIVATE)
		{
			$this->fields['MESSAGE_TYPE'] = IM_MESSAGE_PRIVATE;
			$this->fields['FROM_USER_ID'] = $userId;
			$this->fields['DIALOG_ID'] = $this->chat->getDialogId();

			return;
		}

		if (isset($this->fields['SYSTEM'], $this->server) && $this->fields['SYSTEM'] === 'Y')
		{
			$this->fields['MESSAGE'] = $this->prepareSystemMessage();
		}

		$this->fields['MESSAGE_TYPE'] = IM_MESSAGE_CHAT;
		$this->fields['FROM_USER_ID'] = $userId;
		$this->fields['DIALOG_ID'] = $this->chat->getDialogId();
	}

	private function prepareSystemMessage(): string
	{
		$clientId = $this->server->getClientId();
		$message = $this->fields['MESSAGE'];

		if (!$clientId)
		{
			return $message;
		}

		$result = \Bitrix\Rest\AppTable::getList(
			[
				'filter' => [
					'=CLIENT_ID' => $clientId,
				],
				'select' => [
					'CODE',
					'APP_NAME',
					'APP_NAME_DEFAULT' => 'LANG_DEFAULT.MENU_NAME',
				],
			],
		);
		$result = $result->fetch();
		$moduleName = !empty($result['APP_NAME'])
			? $result['APP_NAME']
			: (!empty($result['APP_NAME_DEFAULT'])
				? $result['APP_NAME_DEFAULT']
				: $result['CODE']
			);

		return "[b]" . $moduleName . "[/b]\n" . $message;
	}

	private function checkAttach(): Result
	{
		$result = new Result();

		if (!isset($this->fields['ATTACH']))
		{
			return $result;
		}

		$attach = CIMMessageParamAttach::GetAttachByJson($this->fields['ATTACH']);
		if ($attach)
		{
			if ($attach->IsAllowSize())
			{
				$this->fields['ATTACH'] = $attach;

				return $result;
			}

			return $result->addError(new ParamError(
				ParamError::ATTACH_ERROR,
				'You have exceeded the maximum allowable size of attach',
			));
		}

		return $result->addError(new ParamError(ParamError::ATTACH_ERROR, 'Incorrect attach params'));
	}

	private function checkKeyboard(): Result
	{
		$result = new Result();

		if (empty($this->fields['KEYBOARD']))
		{
			return $result;
		}

		$keyboard = [];
		$keyboardField = $this->fields['KEYBOARD'];

		if (is_string($keyboardField))
		{
			$keyboardField = \CUtil::JsObjectToPhp($keyboardField);
		}
		if (!isset($keyboardField['BUTTONS']))
		{
			$keyboard['BUTTONS'] = $keyboardField;
		}
		else
		{
			$keyboard = $keyboardField;
		}

		$keyboard['BOT_ID'] = $this->fields['BOT_ID'];
		$keyboard = \Bitrix\Im\Bot\Keyboard::getKeyboardByJson($keyboard);

		if ($keyboard)
		{
			$this->fields['KEYBOARD'] = $keyboard;

			return $result;
		}

		return $result->addError(new ParamError(ParamError::KEYBOARD_ERROR,'Incorrect keyboard params'));
	}

	private function checkMenu(): Result
	{
		$result = new Result();

		if (empty($this->fields['MENU']))
		{
			return $result;
		}

		$menu = [];
		$menuField = $this->fields['MENU'];

		if (is_string($menuField))
		{
			$menuField = \CUtil::JsObjectToPhp($menuField);
		}

		if (!isset($menuField['ITEMS']))
		{
			$menu['ITEMS'] = $menuField;
		}
		else
		{
			$menu = $menuField;
		}

		$menu['BOT_ID'] = $this->fields['BOT_ID'];
		$menu = \Bitrix\Im\Bot\ContextMenu::getByJson($menu);

		if ($menu)
		{
			$this->fields['MENU'] = $menu;

			return $result;
		}

		return $result->addError(new ParamError(ParamError::MENU_ERROR, 'Incorrect menu params'));
	}

	private function checkReply(): Result
	{
		$replyId = isset($this->fields['REPLY_ID']) ? (int)$this->fields['REPLY_ID'] : 0;

		$validator = new ReplyValidator();
		$validationResult = $validator->validate($replyId, $this->chat);

		if (!$validationResult->isSuccess())
		{
			return $validationResult;
		}

		$validated = $validationResult->getResult();
		if (isset($validated['REPLY_ID']))
		{
			$this->fields['PARAMS']['REPLY_ID'] = (int)$validated['REPLY_ID'];
		}

		return $validationResult;
	}

	private function checkParams(): Result
	{
		$checkAuth = isset($this->server) ? $this->server->getAuthType() !== \Bitrix\Rest\SessionAuth\Auth::AUTH_TYPE : true;

		if (
			isset($this->fields['SYSTEM']) && $this->fields['SYSTEM'] === 'Y'
			&& (!$checkAuth || User::getCurrent()->isExtranet())
		)
		{
			$this->fields['SYSTEM'] = 'N';
		}

		if (isset($this->fields['URL_PREVIEW']) && $this->fields['URL_PREVIEW'] === 'N')
		{
			$this->fields['URL_PREVIEW'] = 'N';
		}

		if (isset($this->fields['SKIP_CONNECTOR']) && mb_strtoupper($this->fields['SKIP_CONNECTOR']) === 'Y')
		{
			$this->fields['SKIP_CONNECTOR'] = 'Y';
			$this->fields['SILENT_CONNECTOR'] = 'Y';
		}

		if (!empty($this->fields['TEMPLATE_ID']))
		{
			$this->fields['TEMPLATE_ID'] = mb_substr((string)$this->fields['TEMPLATE_ID'], 0, 255);
		}

		return new Result();
	}

	private function checkStickerParams(): Result
	{
		$result = new Result();

		if (empty($this->fields['STICKER_PARAMS']))
		{
			return $result;
		}

		if (
			!isset($this->fields['STICKER_PARAMS']['id'])
			|| !isset($this->fields['STICKER_PARAMS']['packId'])
			|| !isset($this->fields['STICKER_PARAMS']['packType'])
			|| PackType::tryFrom((string)$this->fields['STICKER_PARAMS']['packType']) === null
		)
		{
			$result->addError(new StickerError(StickerError::STICKER_SENDING_ERROR));

			return $result;
		}

		$stickerParams = StickerService::getStickerMessageParams(
			(int)$this->fields['STICKER_PARAMS']['id'],
			(int)$this->fields['STICKER_PARAMS']['packId'],
			PackType::tryFrom((string)$this->fields['STICKER_PARAMS']['packType']),
		);

		if (empty($stickerParams))
		{
			$result->addError(new StickerError(StickerError::STICKER_SENDING_ERROR));

			return $result;
		}

		$this->fields['MESSAGE'] = '';
		$this->fields['PARAMS'][Params::STICKER_PARAMS] = $stickerParams;

		return $result;
	}

	private function checkAiAssistant(): Result
	{
		$result = new Result();
		$aiAssistantData = [];

		if (isset($this->fields['AI_ASSISTANT']) && is_array($this->fields['AI_ASSISTANT']))
		{
			foreach ($this->fields['AI_ASSISTANT'] as $key => $item)
			{
				if ($key === 'mcpAuthId' && is_numeric($item))
				{
					$aiAssistantData[Params::AI_ASSISTANT_MCP_AUTH_ID] = (int)$item;
				}
			}
		}
		else
		{
			return $result;
		}

		$this->fields['PARAMS'] = [...($this->fields['PARAMS'] ?? []), ...$aiAssistantData];

		return $result;
	}

	private function checkBlock(): Result
	{
		$result = new Result();

		if (empty($this->fields['BLOCK']))
		{
			return $result;
		}

		$builderService = ServiceLocator::getInstance()->get(BuilderService::class);
		$builderResult = $builderService->create($this->fields['BLOCK'], $this->chat);
		if (!$builderResult->isSuccess())
		{
			return $result->addError($builderResult->getError());
		}

		$builder = $builderResult->getBlocksBuilder();
		$this->fields['PARAMS'][Params::BLOCK] = $builder;
		$this->fields['MESSAGE'] = $builder->getPayloadText();

		return $result;
	}

	private function checkContact(): Result
	{
		$result = new Result();
		if (!isset($this->fields['CONTACT']))
		{
			return $result;
		}

		if (!Features::isContactCardAvailable())
		{
			return $result->addError(new ContactCardError(ContactCardError::FEATURE_DISABLED));
		}

		if (!ChatTypePolicy::isAllowed($this->chat))
		{
			return $result->addError(new ContactCardError(ContactCardError::CHAT_TYPE_RESTRICTED));
		}

		$contact = $this->fields['CONTACT'];
		if (
			!is_array($contact)
			|| array_diff(array_keys($contact), ['firstName', 'lastName', 'phones', 'photoId']) !== []
		)
		{
			return $result->addError(new ContactCardError(ContactCardError::INVALID));
		}

		$contactResult = (new ContactCardService())->prepare(
			$contact,
			$this->chat,
			$this->fields['MESSAGE'] ?? null,
		);
		if (!$contactResult->isSuccess())
		{
			return $contactResult;
		}

		$contactFields = $contactResult->getResult();
		$params = $this->fields['PARAMS'] ?? [];
		unset(
			$params[Params::COMPONENT_ID],
			$params[Params::COMPONENT_PARAMS],
			$params[Params::FILE_ID],
		);

		$this->fields['MESSAGE'] = $contactFields['MESSAGE'];
		$this->fields['PARAMS'] = [...$params, ...$contactFields['PARAMS']];
		unset($this->fields['CONTACT']);

		return $result;
	}
}

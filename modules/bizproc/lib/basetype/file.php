<?php

namespace Bitrix\Bizproc\BaseType;

use Bitrix\Bizproc\Internal\Entity\Activity\SettingType;
use Bitrix\Bizproc\Internal\Integration\UI\ParametersFileUploaderContext;
use Bitrix\Bizproc\Internal\Integration\UI\TaskFileTileMetadata;
use Bitrix\Bizproc\Internal\Integration\UI\TaskFileUploaderContext;
use Bitrix\Bizproc\Public\Service\File\ShowFileLinkService;
use Bitrix\Main;
use Bitrix\Bizproc\FieldType;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * Class File
 * @package Bitrix\Bizproc\BaseType
 */
class File extends Base
{
	/**
	 * The id of the task the property belongs to, in the settings of that property. In a form its presence
	 * is the only sign of a task card: every other form of a file field keeps the file input. The REST
	 * layer names the task of a value it internalizes under the same key.
	 */
	public const SETTINGS_TASK_ID = 'TaskId';

	/**
	 * The code of the field, next to the task above. The task alone does not say which field of it a value
	 * belongs to, and a file saved out of that value is a file of that one field.
	 */
	public const SETTINGS_FIELD_NAME = 'FieldName';

	/**
	 * Names the task a card draws the field for. Both renders of the card - the one of the template and
	 * the re-render of the client - pass their fields through here, so the rule stays one.
	 */
	public static function fillTaskIdSetting(
		\CBPDocumentService $documentService,
		array $documentType,
		array $field,
		int $taskId
	): array
	{
		$fieldTypeObject = $documentService->getFieldTypeObject($documentType, $field);
		if ($fieldTypeObject?->getBaseType() !== FieldType::FILE)
		{
			return $field;
		}

		// the task being performed wins over a setting of the template, which names no task of its own
		$field['Settings'] = [self::SETTINGS_TASK_ID => $taskId] + ($field['Settings'] ?? []);

		return $field;
	}

	/**
	 * Tells the type which field of which task a value it is about to internalize belongs to, so that a
	 * file saved out of that value is remembered as a file of that field (rememberTaskFileSavedHere).
	 */
	public static function taskFieldSettings(int $taskId, string $fieldName): array
	{
		return [
			self::SETTINGS_TASK_ID => $taskId,
			self::SETTINGS_FIELD_NAME => $fieldName,
		];
	}

	/**
	 * @return string
	 */
	public static function getType()
	{
		return FieldType::FILE;
	}

	/**
	 * A value refers to a file attached to a workflow or a document.
	 * @return bool
	 */
	public static function isContextFree(): bool
	{
		return false;
	}

	/**
	 * Get formats list.
	 * @return array
	 */
	public static function getFormats()
	{
		$formats = parent::getFormats();
		$formats['src'] = [
			'callable'  => 'formatValueSrc',
			'separator' => ', ',
		];

		$formats['publink'] = [
			'callable'  => 'formatValuePublicLink',
			'separator' => ', ',
		];

		$formats['shortlink'] = [
			'callable'  => 'formatValueShortLink',
			'separator' => ', ',
		];

		$formats['name'] = [
			'callable'  => 'formatValueName',
			'separator' => ', ',
		];

		return $formats;
	}

	/**
	 * The ids a value names when it is an id or a flat list of ids, null for any other shape:
	 * toSingleValue() reads the keys of an associative array as ids, so only this shape is checkable.
	 */
	public static function toIdList(mixed $value): ?array
	{
		$ids = is_array($value) ? $value : [$value];
		if (!array_is_list($ids))
		{
			return null;
		}

		foreach ($ids as $id)
		{
			if (!is_int($id) && !(is_string($id) && preg_match('/^[0-9]+$/D', $id) === 1))
			{
				return null;
			}
		}

		return array_map('strval', $ids);
	}

	/**
	 * Normalize single value.
	 *
	 * @param FieldType $fieldType Document field type.
	 * @param mixed $value Field value.
	 * @return mixed Normalized value
	 */
	public static function toSingleValue(FieldType $fieldType, $value)
	{
		if (is_array($value))
		{
			if (\CBPHelper::isAssociativeArray($value))
			{
				$value = array_keys($value);
			}
			reset($value);
			$value = current($value);
		}

		return $value;
	}

	/**
	 * @param FieldType $fieldType
	 * @param $value
	 * @return string
	 */
	protected static function formatValuePrintable(FieldType $fieldType, $value)
	{
		$value = (int) $value;
		$iterator = \CFile::getByID($value);
		if ($file = $iterator->fetch())
		{
			return (new ShowFileLinkService())->getPrintableLink($file, withNameHash: true);
		}

		return '';
	}

	/**
	 * @param FieldType $fieldType
	 * @param $value
	 * @return string
	 */
	protected static function formatValueSrc(FieldType $fieldType, $value)
	{
		$value = (int) $value;
		$file = \CFile::getFileArray($value);
		if ($file && $file['SRC'])
		{
			return $file['SRC'];
		}
		return '';
	}

	/**
	 * @param FieldType $fieldType
	 * @param $value
	 * @return string
	 */
	protected static function formatValueName(FieldType $fieldType, $value)
	{
		$value = (int) $value;
		$file = \CFile::getFileArray($value);
		if ($file && ($file['ORIGINAL_NAME'] || $file['FILE_NAME']))
		{
			return $file['ORIGINAL_NAME'] ?: $file['FILE_NAME'];
		}
		return '';
	}

	/**
	 * @param FieldType $fieldType
	 * @param $value
	 * @return string
	 */
	protected static function formatValuePublicLink(FieldType $fieldType, $value)
	{
		$fileId = (int) $value;
		if ($fileId)
		{
			return \Bitrix\Bizproc\Controller\File::getPublicLink($fileId);
		}
		return '';
	}

	/**
	 * @param FieldType $fieldType
	 * @param $value
	 * @return string
	 */
	protected static function formatValueShortLink(FieldType $fieldType, $value)
	{
		$pubLink = static::formatValuePublicLink($fieldType, $value);
		if ($pubLink)
		{
			return Main\Engine\UrlManager::getInstance()->getHostUrl().\CBXShortUri::getShortUri($pubLink);
		}
		return '';
	}

	/**
	 * @param FieldType $fieldType Document field type.
	 * @param mixed $value Field value.
	 * @param string $toTypeClass Type class name.
	 * @return null
	 */
	public static function convertTo(FieldType $fieldType, $value, $toTypeClass)
	{
		/** @var Base $toTypeClass */
		$type = $toTypeClass::getType();
		switch ($type)
		{
			case FieldType::FILE:
				$value = (int) $value;
				break;
			default:
				$value = null;
		}

		return $value;
	}

	/**
	 * Return conversion map for current type.
	 * @return array Map.
	 */
	public static function getConversionMap()
	{
		return [
			[
				FieldType::FILE
			]
		];
	}

	/**
	 * @param FieldType $fieldType Document field type.
	 * @param mixed $value Field value.
	 * @param string $toTypeClass Type class name.
	 * @return array
	 */
	public static function convertValueMultiple(FieldType $fieldType, $value, $toTypeClass)
	{
		$value = (array) $value;
		if (\CBPHelper::isAssociativeArray($value))
		{
			$value = array_keys($value);
		}

		return parent::convertValueMultiple($fieldType, $value, $toTypeClass);
	}

	/**
	 * @param int $renderMode Control render mode.
	 * @return bool
	 */
	public static function canRenderControl($renderMode)
	{
		return true;
	}

	/**
	 * @param FieldType $fieldType
	 * @param array $field
	 * @param mixed $value
	 * @param bool $allowSelection
	 * @param int $renderMode
	 * @return string
	 */
	protected static function renderControl(FieldType $fieldType, array $field, $value, $allowSelection, $renderMode)
	{
		if ($renderMode & FieldType::RENDER_MODE_DESIGNER)
		{
			return '';
		}

		$classNameHtml = htmlspecialcharsbx(static::generateControlClassName($fieldType, $field));
		$idHtml = htmlspecialcharsbx(static::generateControlId($field));
		$nameHtml = htmlspecialcharsbx(static::generateControlName($field));

		if ($renderMode & FieldType::RENDER_MODE_PUBLIC)
		{
			$msg = htmlspecialcharsbx(Loc::getMessage('BPDT_FILE_CHOOSE_FILE'));
			$onchange = 'this.nextSibling.textContent = BX.Bizproc.FieldType.File.parseLabel(this.value);';
			$onchange = htmlspecialcharsbx($onchange);

			return <<<HTML
				<div class="{$classNameHtml}">
					<span>
						<span class="webform-small-button">{$msg}</span>
					</span>
					<input type="file" id="{$idHtml}" name="{$nameHtml}" onchange="{$onchange}">
					<span class="bizproc-type-control-file-label"></span>
				</div>
HTML;
		}

		return '<input type="file" class="'.$classNameHtml.'" id="'.$idHtml.'" name="'.$nameHtml.'">';
	}

	/**
	 * @param FieldType $fieldType
	 * @param array $field
	 * @param mixed $value
	 * @param bool $allowSelection
	 * @param int $renderMode
	 * @return string
	 */
	public static function renderControlSingle(FieldType $fieldType, array $field, $value, $allowSelection, $renderMode)
	{
		if ($allowSelection && $renderMode & FieldType::RENDER_MODE_PUBLIC)
		{
			return self::renderPublicSelectableControlSingle($fieldType, $field, $value);
		}

		if ($renderMode & FieldType::RENDER_MODE_MOBILE)
		{
			return self::renderMobileControl($fieldType, $field, $value);
		}

		return
			self::renderTaskControl($fieldType, $field, $renderMode)
			?? parent::renderControlSingle($fieldType, $field, $value, $allowSelection, $renderMode)
		;
	}

	/**
	 * @param FieldType $fieldType Document field type.
	 * @param array $field Form field.
	 * @param mixed $value Field value.
	 * @param bool $allowSelection Allow selection flag.
	 * @param int $renderMode Control render mode.
	 * @return string
	 */
	public static function renderControlMultiple(FieldType $fieldType, array $field, $value, $allowSelection, $renderMode)
	{
		if ($renderMode & FieldType::RENDER_MODE_DESIGNER && !$allowSelection)
		{
			return '';
		}

		if ($allowSelection && $renderMode & FieldType::RENDER_MODE_PUBLIC)
		{
			return self::renderPublicSelectableControlMultiple($fieldType, $field, $value);
		}

		if ($renderMode & FieldType::RENDER_MODE_MOBILE)
		{
			return self::renderMobileControl($fieldType, $field, $value);
		}

		if ($renderMode & FieldType::RENDER_MODE_DESIGNER)
		{
			if (!is_array($value) || is_array($value) && \CBPHelper::isAssociativeArray($value))
			{
				$value = [$value];
			}

			// need to show at least one control
			if (empty($value))
			{
				$value[] = null;
			}

			$controls = [];

			foreach ($value as $k => $v)
			{
				$singleField = $field;
				$singleField['Index'] = $k;
				$controls[] = parent::renderControlSingle($fieldType, $singleField, $v, $allowSelection, $renderMode);
			}

			return static::wrapCloneableControls($controls, static::generateControlName($field));
		}

		return
			self::renderTaskControl($fieldType, $field, $renderMode)
			?? parent::renderControlMultiple($fieldType, $field, $value, $allowSelection, $renderMode)
		;
	}

	private static function renderPublicSelectableControlSingle(FieldType $fieldType, array $field, $value)
	{
		$name = static::generateControlName($field);
		$className = static::generateControlClassName($fieldType, $field);
		$className = str_replace('file', 'file-selectable', $className);

		return sprintf(
			'<input type="text" class="%s" name="%s" value="%s" placeholder="%s" '
				. 'data-role="inline-selector-target" data-select-mode="replace" '
				. 'data-selector-type="file" data-property="%s"/>',
			htmlspecialcharsbx($className),
			htmlspecialcharsbx($name),
			htmlspecialcharsbx((string)$value),
			htmlspecialcharsbx($fieldType->getDescription()),
			htmlspecialcharsbx(Main\Web\Json::encode($fieldType->getProperty()))
		);
	}

	private static function renderPublicSelectableControlMultiple(FieldType $fieldType, array $field, $value)
	{
		if (!is_array($value) || is_array($value) && \CBPHelper::isAssociativeArray($value))
		{
			$value = [$value];
		}

		// need to show at least one control
		if (empty($value))
		{
			$value[] = null;
		}

		$controls = [];

		foreach ($value as $k => $v)
		{
			$singleField = $field;
			$singleField['Index'] = $k;
			$controls[] = static::renderPublicSelectableControlSingle(
				$fieldType,
				$singleField,
				$v
			);
		}

		return static::renderPublicMultipleWrapper($fieldType, $field, $controls);
	}

	/**
	 * The container the card mounts the uploader widget into, drawn instead of the file input when the
	 * property names a task. One container per field however many values it takes - the drop zone of the
	 * widget is one for the whole field, hence the multiple render is caught too.
	 *
	 * The container carries the name of the file the field holds and the link it is served by, so it is
	 * drawn for a performer of the task only; anybody else keeps the file input.
	 */
	private static function renderTaskControl(FieldType $fieldType, array $field, int $renderMode): ?string
	{
		if (!($renderMode & FieldType::RENDER_MODE_PUBLIC))
		{
			return null;
		}

		// one container per field, so neither its name nor its id carries the index of a value
		unset($field['Index']);

		$controlName = static::generateControlName($field);
		$taskContext = TaskFileUploaderContext::createFromTask(
			(int)($fieldType->getSettings()[self::SETTINGS_TASK_ID] ?? 0),
			$controlName
		);

		if ($taskContext === null || !$taskContext->isCurrentUserPerformer())
		{
			return null;
		}

		Main\UI\Extension::load('bizproc.task.file-field');

		$config = [
			'controller' => $taskContext->getUploaderController()->getName(),
			'controllerOptions' => $taskContext->getUploaderControllerOptions(),
			// the value is read by the name of the control and not by the code of the field; the brackets
			// of a multiple field are appended by the uploader itself
			'hiddenFieldName' => $controlName,
			'multiple' => $fieldType->isMultiple(),
			'required' => $fieldType->isRequired(),
			'files' => TaskFileTileMetadata::forFieldValue($taskContext->getFieldValue()),
		];

		// the label stays out of the controller options: they salt the signature of the uploader tokens
		$label = trim(\CBPHelper::stringify($fieldType->getName()));
		if ($label !== '')
		{
			$config['label'] = $label;
		}

		$classNameHtml = htmlspecialcharsbx(static::generateControlClassName($fieldType, $field));
		$idHtml = htmlspecialcharsbx(static::generateControlId($field));
		$configHtml = htmlspecialcharsbx(Main\Web\Json::encode($config));

		return <<<HTML
			<div class="{$classNameHtml}" id="{$idHtml}" data-role="bp-task-file"
				data-testid="task-file-field" data-config="{$configHtml}"></div>
HTML;
	}

	private static function renderMobileControl(FieldType $fieldType, array $field, $value)
	{
		$controlId = static::generateControlId($field);

		/** @var \CMain */
		global $APPLICATION;
		ob_start();
		$APPLICATION->IncludeComponent(
			'bitrix:main.file.input',
			'mobile',
			[
				'MODULE_ID' => 'bizproc',
				'CONTROL_ID' => $controlId,
				'ALLOW_UPLOAD' => 'A',
				'INPUT_NAME' => static::generateControlName($field),
				'INPUT_VALUE' => static::filterParametersControlValue($fieldType, $controlId, $value),
				'MULTIPLE' => $fieldType->isMultiple() ? 'Y' : 'N'
			]
		);

		return ob_get_clean();
	}

	/**
	 * main.file.input registers every file it is shown with as a file of the user for its control, and
	 * acceptParametersFileIds() takes such a file back from the control of a start form parameter. That
	 * control is therefore shown with the ids the rule takes already and no other, or a value sent back in
	 * the request on a repeated show would turn a file of anybody else into a file of the user. A control
	 * of any other field is shown with its value as it is.
	 */
	private static function filterParametersControlValue(
		FieldType $fieldType,
		string $controlId,
		mixed $value
	): mixed
	{
		if (!preg_match('/^id_bizproc(\d+)_([a-z0-9_]+)$/i', $controlId, $matches))
		{
			return $value;
		}

		// the form names the control after the template and the code (ParametersFileUploaderContext);
		// the document is not known here, so an upload bound to a document is not shown again
		$context = new ParametersFileUploaderContext((int)$matches[1], (array)$fieldType->getDocumentType());
		$parameterKey = $matches[2];

		$values = is_array($value) ? $value : [$value];
		$fileIds = [];
		foreach ($values as $item)
		{
			if (is_numeric($item) && (int)$item > 0)
			{
				$fileIds[] = (int)$item;
			}
		}

		$accepted = $fileIds
			? static::acceptParametersFileIds($fieldType, ['Field' => $parameterKey], $context, $fileIds)
			: []
		;

		if (is_array($value))
		{
			return $accepted;
		}

		return $accepted[0] ?? null;
	}

	/**
	 * @param FieldType $fieldType
	 * @param array $field
	 * @param array $request
	 * @return null|int
	 */
	protected static function extractValue(FieldType $fieldType, array $field, array $request)
	{
		$value = parent::extractValue($fieldType, $field, $request);

		if (is_array($value) && !empty($value['name']) && !empty($value['tmp_name']))
		{
			if (!is_uploaded_file($value['tmp_name']))
			{
				$value = null;
				static::addError([
					'code'      => 'ErrorValue',
					'message'   => Loc::getMessage('BPDT_FILE_SECURITY_ERROR'),
					'parameter' => static::generateControlName($field),
				]);
			}
			else
			{
				if (!array_key_exists('MODULE_ID', $value) || $value['MODULE_ID'] == '')
					$value['MODULE_ID'] = 'bizproc';

				$value = \CFile::saveFile($value, 'bizproc_wf');
				if (!$value)
				{
					$value = null;
					static::addError([
						'code'      => 'ErrorValue',
						'message'   => Loc::getMessage('BPDT_FILE_INVALID'),
						'parameter' => static::generateControlName($field),
					]);
				}
			}
		}
		elseif (\CBPActivity::isExpression($value))
		{
			//It`s OK
		}
		elseif (is_numeric($value) && static::isMobileRequest())
		{
			if (isset($request[TaskFileUploaderContext::REQUEST_TASK_ID_KEY]))
			{
				// an answer to a task: a file of bizproc is not a file of the field by its module alone
				$taskContext = TaskFileUploaderContext::createFromRequest(
					$request,
					static::generateFieldControlName($field)
				);
				$value = $taskContext === null ? null : static::acceptTaskFileId($taskContext, (int)$value);
			}
			else
			{
				// a file of bizproc is not a file of the field by its module alone either
				$value = static::acceptParametersFileIds(
					$fieldType,
					$field,
					ParametersFileUploaderContext::fromRequest($request),
					[(int)$value]
				)[0] ?? null;
			}
		}
		elseif (is_string($value) && $value !== '')
		{
			$taskContext = TaskFileUploaderContext::createFromRequest(
				$request,
				static::generateFieldControlName($field)
			);

			if ($taskContext !== null)
			{
				$value = is_numeric($value)
					? static::acceptTaskFileId($taskContext, (int)$value)
					: static::resolveTaskFileToken($taskContext, $field, $value)
				;
			}
			else
			{
				// from mobile

				$unsignedValue = \CBPDocument::unSignParameters($value);
				if (isset($unsignedValue[0]) && is_numeric($unsignedValue[0]) && (int)$unsignedValue[0] > 0)
				{
					$value = (int)$unsignedValue[0];
				}
				else
				{
					$value = null;
				}
			}
		}
		else
		{
			$value = null;
		}

		return $value;
	}

	/** Whether the value comes from the mobile application. */
	protected static function isMobileRequest(): bool
	{
		return defined('BX_MOBILE');
	}

	/** The name of the control of the field itself, the index of a multiple value left out. */
	private static function generateFieldControlName(array $field): string
	{
		unset($field['Index']);

		return static::generateControlName($field);
	}

	/**
	 * The one rule an id of a file of a task field is taken by, shared by both branches the value arrives
	 * through: the form of the card (extractValue above) and the fields of a decision
	 * (CBPRequestInformationActivity::prepareResponseFields). An id is taken from a performer of the task
	 * and only where it is a value of this field already, an upload of this field not pinned yet, or a
	 * file this request saved for this field (internalizeValue below). Any other id of the portal names a
	 * file the performer never had, and the link that serves it asks for no authorization.
	 */
	public static function acceptTaskFileId(TaskFileUploaderContext $taskContext, int $fileId): ?int
	{
		return static::acceptTaskFileIds($taskContext, [$fileId])[0] ?? null;
	}

	/**
	 * The same rule over a whole value at once: the ids that are no value of the field yet are asked of
	 * the uploads in one select instead of a select per value.
	 *
	 * Whose task it is comes first: the context may be built out of an id a caller took from a request -
	 * the settings form of an activity in the designer is read through extractValue() as well - so nothing
	 * about the field is told to anybody but a performer.
	 *
	 * @param int[] $fileIds
	 * @return int[] those of the ids the rule takes, in the order they were given
	 */
	public static function acceptTaskFileIds(TaskFileUploaderContext $taskContext, array $fileIds): array
	{
		if (!$taskContext->isCurrentUserPerformer())
		{
			return [];
		}

		$fieldValue = $taskContext->getFieldValue();
		$currentValues = is_array($fieldValue) ? $fieldValue : [$fieldValue];

		$current = [];
		foreach ($currentValues as $value)
		{
			if (is_numeric($value))
			{
				$current[(int)$value] = true;
			}
		}

		$saved = [];
		$candidates = [];
		foreach ($fileIds as $fileId)
		{
			$fileId = (int)$fileId;
			if ($fileId <= 0 || isset($current[$fileId]))
			{
				continue;
			}

			if ($taskContext->hasServerSavedFileId($fileId))
			{
				$saved[$fileId] = true;
			}
			else
			{
				$candidates[$fileId] = $fileId;
			}
		}

		$pending = $candidates
			? array_flip($taskContext->filterPendingFileIds(array_values($candidates)))
			: []
		;

		$accepted = [];
		foreach ($fileIds as $fileId)
		{
			$fileId = (int)$fileId;
			if (
				$fileId > 0
				&& (isset($current[$fileId]) || isset($saved[$fileId]) || isset($pending[$fileId]))
			)
			{
				$accepted[] = $fileId;
			}
		}

		return $accepted;
	}

	/**
	 * The rule a bare id of a file is taken by from the mobile application outside of a task - the start form
	 * of a workflow, where no client-side id names a file of the user by itself. An id is taken where it is
	 * the default value of the property, an upload of the current user through ParametersUploaderController
	 * for this start not pinned yet, or a file main.file.input of this control holds as an upload of the
	 * current user. The control is told by the template of the start, so without a context only the default
	 * value is taken. main.file.input does not tell the document: its list is filled by the uploads of this
	 * user and the files the control was shown to this user with, so it gives back nothing but his own files.
	 *
	 * @param int[] $fileIds
	 * @return int[] those of the ids the rule takes, in the order they were given
	 */
	public static function acceptParametersFileIds(
		FieldType $fieldType,
		array $field,
		?ParametersFileUploaderContext $context,
		array $fileIds
	): array
	{
		$candidates = [];
		foreach ($fileIds as $fileId)
		{
			$fileId = (int)$fileId;
			if ($fileId > 0)
			{
				$candidates[$fileId] = $fileId;
			}
		}

		$default = [];
		$property = $fieldType->getProperty();
		foreach ((array)($property['Default'] ?? []) as $value)
		{
			if (is_numeric($value))
			{
				$default[(int)$value] = true;
			}
		}

		$accepted = array_intersect_key($candidates, $default);
		$rest = array_diff_key($candidates, $accepted);

		if ($rest && $context !== null)
		{
			foreach ($context->filterPendingFileIds(array_values($rest)) as $fileId)
			{
				$accepted[$fileId] = $fileId;
			}

			$rest = array_diff_key($rest, $accepted);
		}

		if ($rest && $context !== null)
		{
			$controlId = $context->getMobileControlId((string)($field['Field'] ?? ''));
			$sessionIds = Main\UI\FileInputUtility::instance()->checkFiles($controlId, array_values($rest));
			foreach ((array)$sessionIds as $fileId)
			{
				$accepted[(int)$fileId] = (int)$fileId;
			}
		}

		$result = [];
		foreach ($fileIds as $fileId)
		{
			$fileId = (int)$fileId;
			if (isset($accepted[$fileId]))
			{
				$result[] = $fileId;
			}
		}

		return $result;
	}

	private static function resolveTaskFileToken(
		TaskFileUploaderContext $taskContext,
		array $field,
		string $token
	): ?int
	{
		$fileId = $taskContext->resolveToken($token);

		if ($fileId === null)
		{
			static::addError([
				'code' => 'ErrorValue',
				'message' => Loc::getMessage('BPDT_FILE_NOT_UPLOADED'),
				'parameter' => static::generateControlName($field),
			]);
		}

		return $fileId;
	}

	public static function externalizeValue(FieldType $fieldType, $context, $value)
	{
		if ($context === 'rest' && is_numeric($value))
		{
			return \CRestUtil::GetFile($value);
		}

		// A file value is an id, a list of ids or a map of ids (the iblock document reads files as id => src):
		// any other array (the shape of an upload, name and tmp_name) never went through the is_uploaded_file()
		// gate of extractValue(), and a document would save tmp_name, any file of the server.
		if ($context !== FieldType::VALUE_CONTEXT_REST && is_array($value) && !self::isKeyedByIds($value))
		{
			return null;
		}

		return parent::externalizeValue($fieldType, $context, $value);
	}

	private static function isKeyedByIds(array $value): bool
	{
		foreach ($value as $key => $item)
		{
			if (!is_int($key) || is_array($item) || is_object($item))
			{
				return false;
			}
		}

		return true;
	}

	public static function internalizeValue(FieldType $fieldType, $context, $value)
	{
		if ($context === 'rest')
		{
			$fileFields = \CRestUtil::saveFile($value);

			if ($fileFields)
			{
				$fileFields['MODULE_ID'] = 'bizproc';
				$fileId = (int) \CFile::saveFile($fileFields, 'bizproc_rest');
				static::rememberTaskFileSavedHere($fieldType, $fileId);

				return $fileId;
			}
		}

		return parent::internalizeValue($fieldType, $context, $value);
	}

	/**
	 * Remembers the file just saved out of the data of the request as a file of the field the property
	 * names (taskFieldSettings above). Nothing about the b_file record tells it from a file of anybody
	 * else, so what is remembered is that this request saved it for this field - what
	 * acceptTaskFileIds() asks. A property naming no task is remembered of nothing.
	 */
	private static function rememberTaskFileSavedHere(FieldType $fieldType, int $fileId): void
	{
		$settings = $fieldType->getSettings();

		TaskFileUploaderContext::registerServerSavedFileId(
			(int)($settings[self::SETTINGS_TASK_ID] ?? 0),
			(string)($settings[self::SETTINGS_FIELD_NAME] ?? ''),
			$fileId
		);
	}

	public static function getAiSettingType(): SettingType
	{
		return new SettingType(
			name: static::getType(),
			description: 'The value is numeric reference to ID of file in Bitrix24 database',
		);
	}

	public static function clearValueSingle(FieldType $fieldType, $value)
	{
		$file = \CFile::getByID($value)->fetch();
		if ($file && $file['MODULE_ID'] === 'bizproc')
		{
			\CFile::Delete($file['ID']);
		}
	}
}

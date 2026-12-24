<?php

namespace Bitrix\Bizproc\Api\Enum\Template;

enum TemplateChangeElementType: string
{
	case Block = 'block';
	case BlockTitle = 'blockTitle';
	case BlockComment = 'blockComment';
	case BlockActivation = 'blockActivation';
	case BlockSetting = 'blockSetting';
	case BlockSettings = 'blockSettings';
	case Connection = 'connection';
	case TemplateName = 'templateName';
	case TemplateDescription = 'templateDescription';
	case Parameter = 'parameter';
	case Variable = 'variable';
	case Constant = 'constant';
	case Port = 'port';
	case Card = 'card';
	case Condition = 'condition';
	case Output = 'output';
	case Action = 'action';
	case Filter = 'filter';
	case Loop = 'loop';
	case Relations = 'relations';
	case BaseSettings = 'baseSettings';
	case Rules = 'rules';
	case Ports = 'ports';
	case Appearance = 'appearance';
	case Lane = 'lane';
	case TemplateBlock = 'templateBlock';
	case TemplateActivation = 'templateActivation';
	case TemplateAutoExecute = 'templateAutoExecute';
	case TemplateTracking = 'templateTracking';
	case Pilot = 'pilot';

	/**
	 * Lines of one block: they share its id, and the block leaving the template takes all of them with it.
	 */
	public function isBlockLine(): bool
	{
		return match ($this)
		{
			self::Block,
			self::BlockTitle,
			self::BlockComment,
			self::BlockActivation,
			self::BlockSetting,
			self::BlockSettings,
			self::Connection,
			self::Port,
			self::Card,
			self::Condition,
			self::Output,
			self::Action,
			self::Filter,
			self::Loop,
			self::Relations,
			self::BaseSettings,
			self::Rules,
			self::Ports,
			self::Appearance,
			self::Lane => true,
			default => false,
		};
	}
}

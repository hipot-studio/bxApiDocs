<?php

namespace Bitrix\Bizproc\Integration;

use Bitrix\Bizproc\Integration\Im\AgentAccessRequestNotification;
use Bitrix\Bizproc\Integration\Im\ChatInviteRefusalNotification;
use Bitrix\Bizproc\Integration\Im\TemplateNoteNotification;
use Bitrix\Bizproc\Integration\Im\TemplatePublicationRequestNotification;
use Bitrix\Bizproc\Internal\Service\Approval\Notification\AutoApprovalNotification;
use Bitrix\Main\Localization\Loc;

class NotifySchema
{
	public static function onGetNotifySchema()
	{
		return [
			'bizproc' => [
				'NAME' => Loc::getMessage('BIZPROC_NOTIFY_SCHEMA_GROUP'),
				'PRODUCT_SOURCE' => [
					'ID' => 'bizproc',
					'NAME' => Loc::getMessage('BIZPROC_NOTIFY_SCHEMA_PRODUCT_SOURCE_NAME'),
					'DESCRIPTION' => Loc::getMessage('BIZPROC_NOTIFY_SCHEMA_PRODUCT_SOURCE_DESCRIPTION'),
					'ICON' => ['TYPE' => 'named', 'VALUE' => 'business_process'],
					'SORT' => 100,
				],
				'NOTIFY' => [
					'activity' => [
						'NAME' => Loc::getMessage('BIZPROC_NOTIFY_SCHEMA_ACTIVITY'),
						'PUSH' => 'Y',
					],
					'delegate_task' => [
						'NAME' => Loc::getMessage('BIZPROC_NOTIFY_SCHEMA_DELEGATE_TASK'),
						"MAIL" => "N",
						"PUSH" => "Y",
					],
					AutoApprovalNotification::NOTIFY_EVENT => [
						'NAME' => Loc::getMessage('BIZPROC_NOTIFY_SCHEMA_AUTO_APPROVAL'),
						'MAIL' => 'N',
						'PUSH' => 'Y',
					],
					'wi_locked' => [
						'NAME' => Loc::getMessage('BIZPROC_NOTIFY_SCHEMA_WI_LOCKED'),
						"MAIL" => "N",
						"PUSH" => "N",
						"DISABLED" => [
							IM_NOTIFY_FEATURE_PUSH,
						],
					],
					TemplateNoteNotification::NOTIFY_EVENT => [
						'NAME' => Loc::getMessage('BIZPROC_NOTIFY_SCHEMA_TEMPLATE_NOTE_MENTION'),
						'MAIL' => 'N',
						'PUSH' => 'Y',
					],
					TemplatePublicationRequestNotification::NOTIFY_EVENT => [
						'NAME' => Loc::getMessage('BIZPROC_NOTIFY_SCHEMA_TEMPLATE_PUBLICATION_REQUEST'),
						'MAIL' => 'N',
						'PUSH' => 'Y',
					],
					AgentAccessRequestNotification::NOTIFY_EVENT => [
						'NAME' => Loc::getMessage('BIZPROC_NOTIFY_SCHEMA_AI_AGENT_ACCESS_REQUEST'),
						'MAIL' => 'N',
						'PUSH' => 'Y',
					],
					ChatInviteRefusalNotification::NOTIFY_EVENT => [
						'NAME' => Loc::getMessage('BIZPROC_NOTIFY_SCHEMA_WORKFLOW_CHAT_INVITE_REFUSED'),
						'MAIL' => 'N',
						'PUSH' => 'Y',
					],
				],
			],
		];
	}
}

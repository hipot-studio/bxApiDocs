<?php

/**
 * Класс-контейнер событий модуля <b>bizproc</b>.
 * Для D7 показана обычная регистрация с объектом события. Методы регистрации с суффиксом Compatible передают значения параметров отдельно.
 *
 * @link https://dev.1c-bitrix.ru/api_help/bizproc/events/index.php
 */
class _CEventsBizproc
{
    /**
     * После вставки записи в историю в CBPHistoryService::AddHistory.
     * Массив содержит ID записи и тройку DOCUMENT_ID.
     *
     * @see http://dev.1c-bitrix.ru/api_help/bizproc/events/index.php
     *
     * @author Bitrix
     */
    public static function OnAddToHistory($arEventParams) {}

    /**
     * Перед удалением файла из истории. Если обработчики зарегистрированы,
     * каждый должен вернуть строго true для удаления файла.
     * <i>Вызывается в методе:</i><br>
     * CBPAllHistoryService::DeleteHistory<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/bizproc/events/index.php
     *
     * @author Bitrix
     */
    public static function OnBeforeDeleteFileFromHistory($id, $documentId) {}

    /**
     * при создании экземпляра бизнес-процесса.
     * <i>Вызывается в методе:</i><br>
     * CBPRuntime::CreateWorkflow<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/bizproc/events/index.php
     *
     * @author Bitrix
     */
    public static function OnCreateWorkflow($workflowTemplateId, $documentId, &$workflowParameters, $workflowId) {}

    /**
     * при создании задания бизнес-процесса.
     * <i>Вызывается в методе:</i><br>
     * CBPTaskService::Add<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/bizproc/events/index.php
     *
     * @author Bitrix
     */
    public static function OnTaskAdd($taskId, $arFields) {}

    /**
     * при удалении задания бизнес-процесса.
     * <i>Вызывается в методе:</i><br>
     * CBPAllTaskService::DeleteByWorkflow<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/bizproc/events/index.php
     *
     * @author Bitrix
     */
    public static function OnTaskDelete($taskId) {}

    /**
     * после того, как производится удаление записи о задании пользователя. Если в БП несколько заданий (для разных пользователей) событие вызовется несколько раз.
     * <i>Вызывается в методе:</i><br>
     * CBPAllTaskService::MarkCompleted<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/bizproc/events/index.php
     *
     * @author Bitrix
     */
    public static function OnTaskMarkCompleted($taskId, $userId, $status) {}

    /**
     * при обновлении задания бизнес-процесса.
     * <i>Вызывается в методе:</i><br>
     * CBPTaskService::Update<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/bizproc/events/index.php
     *
     * @author Bitrix
     */
    public static function OnTaskUpdate($id, $arFields) {}

    /**
     * при делегировании задачи.
     * <i>Вызывается в методе:</i><br>
     * CBPTaskService::delegateTask<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/bizproc/events/index.php
     *
     * @author Bitrix
     */
    public static function OnTaskDelegate($taskId, $fromUserId, $toUserId) {}

    /**
     * После снятия отметки о завершении задания у указанных пользователей.
     * Источник: classes/general/taskservice.php.
     */
    public static function OnTaskMarkUnCompleted($taskId, $userIds, $status)
    {
    }

    /**
     * При переходе процесса в Completed или Terminated. Передаются ID и итоговый статус.
     * Источник: classes/general/stateservice.php.
     */
    public static function OnWorkflowComplete($workflowId, $status)
    {
    }

    /**
     * После удаления шаблона. Параметр ID.
     * Источник: classes/general/workflowtemplateloader.php.
     */
    public static function onAfterWorkflowTemplateDelete(\Bitrix\Main\Event $event)
    {
    }

    /**
     * После добавления шаблона. Параметр FIELDS.
     * Источник: classes/general/workflowtemplateloader.php.
     */
    public static function onAfterWorkflowTemplateAdd(\Bitrix\Main\Event $event)
    {
    }

    /**
     * После изменения шаблона. Параметры ID и FIELDS.
     * Источник: classes/general/workflowtemplateloader.php.
     */
    public static function onAfterWorkflowTemplateUpdate(\Bitrix\Main\Event $event)
    {
    }

    /**
     * После принудительного удаления экземпляра бизнес-процесса. Параметр ID.
     * Источник: classes/general/document.php.
     */
    public static function onAfterWorkflowKill(\Bitrix\Main\Event $event)
    {
    }

    /**
     * При сборе каталогов внешних узлов. Параметр sectionId. Успешный результат может содержать список путей в dirs.
     * Источник: lib/Public/Service/Template/NodesInstallerService.php.
     */
    public static function onGetExternalNodesDirs(\Bitrix\Main\Event $event)
    {
    }

    /**
     * При сборе селекторов мастера настройки шаблона. Полное имя регистрации SetupTemplateActivitySelectorProvider::onProvideSelectors. Параметров события нет.
     * Источник: lib/Internal/Entity/Activity/SetupTemplateActivity/EntitySelector/SelectorProvider.php.
     */
    public static function onProvideSelectors(\Bitrix\Main\Event $event)
    {
    }

    /**
     * После добавления комментария. Параметры workflowId и userId.
     * Источник: lib/Api/Service/WorkflowCommentService.php, lib/Internal/Event/WorkflowCommentEvent.php.
     */
    public static function onWorkflowCommentAdded(\Bitrix\Bizproc\Internal\Event\WorkflowCommentEvent $event)
    {
    }

    /**
     * После удаления комментария. Параметры workflowId и userId автора.
     * Источник: lib/Api/Service/WorkflowCommentService.php, lib/Internal/Event/WorkflowCommentEvent.php.
     */
    public static function onWorkflowCommentDeleted(\Bitrix\Bizproc\Internal\Event\WorkflowCommentEvent $event)
    {
    }

    /**
     * После отметки всех комментариев прочитанными. Параметры workflowId и userId.
     * Источник: lib/Api/Service/WorkflowCommentService.php, lib/Internal/Event/WorkflowCommentEvent.php.
     */
    public static function onWorkflowAllCommentViewed(\Bitrix\Bizproc\Internal\Event\WorkflowCommentEvent $event)
    {
    }

    /**
     * При сборе доступных типов документов для селектора. Настройки модуля обработчик получает через loadModuleParameters().
     * Источник: lib/integration/ui/entityselector/documenttypeprovider.php, lib/Public/Event/Document/OnGetDocumentTypeEvent/OnGetDocumentTypeEvent.php.
     */
    public static function onGetDocumentType(\Bitrix\Bizproc\Public\Event\Document\OnGetDocumentTypeEvent\OnGetDocumentTypeEvent $event)
    {
    }

    /**
     * При сборе дополнительных типов полей документов. Обработчик добавляет описания через addFieldTypes().
     * Источник: lib/Public/Entity/Document/Workflow.php, lib/Public/Event/Document/OnGetDocumentFieldTypesEvent/OnGetDocumentFieldTypesEvent.php.
     */
    public static function onGetDocumentFieldTypes(\Bitrix\Bizproc\Public\Event\Document\OnGetDocumentFieldTypesEvent\OnGetDocumentFieldTypesEvent $event)
    {
    }

    /**
     * При передаче введённых пользователем данных мастера настройки. Параметры instanceId, userId, templateId, constantValues, skipAccessValidation и applyDefaults.
     * Источник: lib/Internal/Service/SetupTemplate/SetupTemplateService.php, lib/Internal/Event/SetupTemplateUserInputEvent.php.
     */
    public static function SetupTemplateUserInput(\Bitrix\Bizproc\Internal\Event\SetupTemplateUserInputEvent $event)
    {
    }
}

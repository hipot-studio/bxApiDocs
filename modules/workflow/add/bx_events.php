<?php

/**
 * В проверенной копии модуля workflow не найдено отправки PHP-событий от workflow.
 * CWorkflow ставит в очередь почтовые события WF_STATUS_CHANGE и WF_NEW_DOCUMENT
 * через CEvent::Send(). Эти имена используются для почтовых шаблонов.
 *
 * Источник: ../classes/general/workflow.php.
 * @link https://dev.1c-bitrix.ru/api_help/workflow/index.php
 */

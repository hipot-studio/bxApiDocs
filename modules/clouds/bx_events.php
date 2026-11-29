<?php

/**
 * Класс-контейнер событий модуля <b>clouds</b>.
 * OnGetStorageService вызывается без аргументов. Обработчик возвращает объект CCloudStorageService, который регистрируется по GetID(). Источник: classes/general/storage.php.
 *
 * @link https://dev.1c-bitrix.ru/api_help/clouds/events/index.php
 */
class _CEventsClouds
{
    /**
     * для подключения пользовательских облачных хранилищ.
     * <i>Вызывается в методе:</i><br>
     * CCloudStorage::_init<br><br>.
     *
     * @see http://dev.1c-bitrix.ru/api_help/clouds/events/index.php
     *
     * @author Bitrix
     */
    public static function OnGetStorageService() {}

    /**
     * При истечении токена хранилища. Обработчик может вернуть обновлённые настройки.
     * Источник: classes/general/storage_bucket.php.
     */
    public static function OnExpiredToken($arBucket)
    {
    }

    /**
     * После сохранения файла в хранилище.
     * Источник: classes/general/storage_bucket.php.
     */
    public static function OnAfterSaveFile($bucket, $arFile, $filePath)
    {
    }

    /**
     * После удаления файла из хранилища.
     * Источник: classes/general/storage_bucket.php.
     */
    public static function OnAfterDeleteFile($bucket, $eventData, $filePath)
    {
    }

    /**
     * После копирования файла в хранилище.
     * Источник: classes/general/storage_bucket.php.
     */
    public static function OnAfterCopyFile($bucket, $arFile, $filePath)
    {
    }

    /**
     * После переименования файла в хранилище.
     * Источник: classes/general/storage_bucket.php.
     */
    public static function OnAfterRenameFile($bucket, $sourcePath, $targetPath)
    {
    }

    /**
     * После подготовки уменьшенного изображения. Путь к кешированному файлу передаётся по ссылке.
     * Источник: classes/general/storage.php.
     */
    public static function OnAfterResizeImage($delayedResize, &$cacheImageFile)
    {
    }

    /**
     * После завершения составной загрузки. Массив fileData содержит size.
     * Источник: classes/general/storage_upload.php.
     */
    public static function OnAfterCompleteMultipartUpload($bucket, $fileData, $filePath)
    {
    }
}

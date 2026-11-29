<?php

namespace Bitrix\Disk\Document\CloudImport;

class UploadFileManager extends \Bitrix\Disk\Bitrix24Disk\UploadFileManager
{
	public function __construct()
	{
		parent::__construct();
		$this->tmpFileClass = TmpFile::className();
	}
}

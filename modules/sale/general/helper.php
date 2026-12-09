<?
IncludeModuleLangFile(__FILE__);

class CSaleHelper
{
	public static function IsAssociativeArray($ar)
	{
		if (count($ar) <= 0)
			return false;

		$fl = false;

		$arKeys = array_keys($ar);
		$ind = -1;
		foreach ($arKeys as $key)
		{
			$ind++;
			if ($key."!" !== $ind."!" && "".$key !== "n".$ind)
			{
				$fl = true;
				break;
			}
		}

		return $fl;
	}

	/**
	* Writes to /bitrix/modules/sale.log
	*
	* @param string $text message to write
	* @param array $arVars array (varname => value) to print out variables
	* @param string $code log record tag
	*/
	public static function WriteToLog($text, $arVars = array(), $code = "")
	{
		$filename = $_SERVER["DOCUMENT_ROOT"]."/bitrix/modules/sale.log";

		if ($f = fopen($filename, "a"))
		{
			fwrite($f, date("Y-m-d H:i:s")." - ".$code." - ".$text."\n");

			if (is_array($arVars))
			{
				foreach ($arVars as $varName => $varData)
				{
					fwrite($f, $varName.": ");
					fwrite($f, print_r($varData, true));
					fwrite($f, "\n");
				}
			}

			fwrite($f, "\n");
			fclose($f);
		}
	}

	/**
	 * @param $fieldId
	 * @param $arField
	 * @param $fieldName
	 * @param $formName
	 * @param string $controlId id of the control; empty keeps the markup without id
	 * @return string
	 * @deprecated
	 */
	public static function getAdminHtml($fieldId, $arField, $fieldName, $formName, string $controlId = '')
	{
		$arField["VALUE"] = CSaleDeliveryHelper::getConfValue($arField);
		$resultHtml = '';
		$name = htmlspecialcharsbx($fieldName.($fieldId <> '' ? '['.$fieldId.']' : ''));

		$idAttribute = '';
		if ($controlId !== '' && self::isAdminControlLabelable($arField['TYPE'] ?? ''))
		{
			$idAttribute = 'id="'.htmlspecialcharsbx($controlId).'" ';
			if (isset($arField['MCS_ID']))
			{
				$titleId = self::getAdminMultilineTitleId($fieldName, $arField['MCS_ID']);
				$idAttribute .= 'aria-labelledby="'.htmlspecialcharsbx($titleId).'" ';
			}
		}

		if(isset($arField['PRE_TEXT']))
			$resultHtml = $arField['PRE_TEXT'].' ';

		if(isset($arField['BLOCK_HIDEABLE']))
			$resultHtml .= '<a href="javascript:void(0);" style="border-bottom: 1px dashed; text-decoration: none;">';

		switch ($arField["TYPE"])
		{
			case "TEXT_RO":  //read only text

				$resultHtml .= htmlspecialcharsbx($arField["VALUE"]);

			break;

			case "CHECKBOX":

				$resultHtml .= '<input '.
									'type="checkbox" '.
									$idAttribute.
									'name="'.$name.'" '.
									'value="Y" '.
									($arField["VALUE"] == "Y" ? "checked=\"checked\"" : "");

				if(isset($arField['HIDE_BY_NAMES']) && is_array($arField['HIDE_BY_NAMES']))
						$resultHtml .= 'onclick="hideFormElementsByNames(this, '.CUtil::PhpToJSObject($arField['HIDE_BY_NAMES']).');"';

				$resultHtml .= '/>';

				if(isset($arField['HIDE_BY_NAMES']) && is_array($arField['HIDE_BY_NAMES']))
				{
					$resultHtml .= '
					<script>
						BX.ready(
							function(){
								var cbObj = document.forms["'.$formName.'"]["'.$name.'"];

								if(cbObj)
									hideFormElementsByNames(cbObj, '.CUtil::PhpToJSObject($arField['HIDE_BY_NAMES']).');
							}
						);
					</script>';
				}

			break;

			case "RADIO":

				foreach ($arField["VALUES"] as $value => $title)
				{
					$resultHtml .= '<input type="radio"
										id="hc_'.htmlspecialcharsbx($fieldId).'_'.htmlspecialcharsbx($value).'"'.
										'name="'.$name.'" '.
										'value="'.htmlspecialcharsbx($value).'"'.
										($value == $arField["VALUE"] ? " checked=\"checked\"" : "").' />'.
										'<label for="hc_'.htmlspecialcharsbx($fieldId).'_'.htmlspecialcharsbx($value).'">'.
										htmlspecialcharsbx($title).'</label><br />';
				}

			break;

			case "PASSWORD":

				$resultHtml .= '<input '.
									'type="password" '.
									$idAttribute.
									'name="'.$name.'" '.
									'value="'.htmlspecialcharsbx($arField["VALUE"]).'" />';

			break;

			case "DROPDOWN":

				$resultHtml .= '<select '.$idAttribute.'name="'.$name.'" ';

				if(isset($arField['ONCHANGE']))
					$resultHtml .= ' onchange = "'.$arField['ONCHANGE'].'"';

				$resultHtml .='>';

				foreach ($arField["VALUES"] as $value => $title)
				{
					$resultHtml .= '<option '.
										'value="'.htmlspecialcharsbx($value).'"'.
										($value == $arField["VALUE"] ? " selected=\"selected\"" : "").'>'.
										htmlspecialcharsbx($title).
									'</option>';
				}

				$resultHtml .= '</select>';

			break;

			case "MULTISELECT":
				$resultHtml .= '<select '.$idAttribute.'name="'.$name.'" multiple="multiple">';

				foreach ($arField["VALUES"] as $value => $title)
					$resultHtml .= '<option '.
										'value="'.htmlspecialcharsbx($value).'"'.
										(in_array($value, $arField["VALUE"]) ? " selected=\"selected\"" : "").'>'.
										htmlspecialcharsbx($title).
									'</option>';

				$resultHtml .= '</select>';
			break;

			case "SECTION":
			case "TEXT_CENTERED":
			case "MULTI_CONTROL_STRING":

				$resultHtml .= htmlspecialcharsbx($arField["TITLE"]);

			break;

			case "CUSTOM":
				$resultHtml .=  $arField["VALUE"];
			break;

			default:
				$resultHtml .= '<input type="text"'.
									($idAttribute !== '' ? ' '.$idAttribute : '').
									'name="'.$name.'" '.
									'value="'.htmlspecialcharsbx($arField["VALUE"]).'" '.
									(isset($arField["SIZE"]) ? 'size="'.$arField["SIZE"].'"' : '').
								'/>';
		}

		if(isset($arField['BLOCK_HIDEABLE']))
			$resultHtml .= '</a>';

		if(isset($arField['POST_TEXT'])):
			$resultHtml .= ' '.$arField['POST_TEXT'];
		endif;

		return $resultHtml;
	}

	/**
	 * Id for the control of getAdminHtml() built from the name of the field.
	 *
	 * @param string $fieldName
	 * @param string|int $fieldId
	 * @return string
	 */
	public static function getAdminControlId($fieldName, $fieldId): string
	{
		$id = preg_replace('/[^A-Za-z0-9_-]+/', '_', $fieldName.'_'.$fieldId);

		return trim($id, '_');
	}

	private static function getAdminMultilineTitleId($fieldName, $multiControlId): string
	{
		return self::getAdminControlId($fieldName, $multiControlId).'_title';
	}

	private static function isAdminControlLabelable($type): bool
	{
		return !in_array(
			$type,
			['TEXT_RO', 'RADIO', 'SECTION', 'TEXT_CENTERED', 'MULTI_CONTROL_STRING', 'CUSTOM'],
			true
		);
	}

	/**
	 * @param array $arMultiControlQuery
	 * @param string $fieldName name of the fields passed to getAdminHtml(); empty keeps the title without id
	 * @return string
	 */
	public static function getAdminMultilineControl($arMultiControlQuery, string $fieldName = '')
	{
		$resultHtml = '';

		if(is_array($arMultiControlQuery))
		{
			reset($arMultiControlQuery);
			$key = key($arMultiControlQuery);
			if(isset($arMultiControlQuery[$key]['ITEMS']) && isset($arMultiControlQuery[$key]['CONFIG']))
			{
				$multiHtml = implode(' ', $arMultiControlQuery[$key]['ITEMS']);
				$titleId = $fieldName !== '' ? self::getAdminMultilineTitleId($fieldName, $key) : '';
				$resultHtml = self::wrapAdminHtml($multiHtml, $arMultiControlQuery[$key]['CONFIG'], '', $titleId);
			}
		}

		return $resultHtml;
	}

	/**
	 * @param string $controlHtml
	 * @param array $arConfig
	 * @param string $controlId id given to getAdminHtml(); the title becomes its label
	 * @param string $titleId id of the title cell, for controls labelled by it
	 * @return string
	 */
	public static function wrapAdminHtml($controlHtml, &$arConfig, string $controlId = '', string $titleId = '')
	{
		$wrapHtml = '';

		$title = htmlspecialcharsbx($arConfig["TITLE"]).':';
		if ($controlId !== '' && self::isAdminControlLabelable($arConfig['TYPE'] ?? ''))
		{
			$title = '<label for="'.htmlspecialcharsbx($controlId).'">'.$title.'</label>';
		}
		$titleIdAttribute = $titleId !== '' ? ' id="'.htmlspecialcharsbx($titleId).'"' : '';

		$tdStyle = isset($arConfig["TOP_LINE"]) && $arConfig["TOP_LINE"] == "Y" ? ' border-top: 1px solid #DDDDDD;' : '';

		switch ($arConfig["TYPE"])
		{
			case "SECTION":
				$wrapHtml .= '<tr class="heading"><td colspan="2">'.$controlHtml.'</td></tr>';
			break;

			case "TEXT_CENTERED":
				$wrapHtml .= '<tr';

				if(isset($arConfig["BLOCK_HIDEABLE"]))
					$wrapHtml .= ' onclick="BX.Sale.PaySystem.toggleNextSiblings(this,'.intval($arConfig["BLOCK_LENGTH"]).');" class="ps-admin-hide" ';

				$wrapHtml .= '><td style="text-align: center; font-weight: bold;'.$tdStyle.'" colspan="2">'.$controlHtml;

				if(isset($arConfig["BLOCK_DELETABLE"]))
					$wrapHtml .= '&nbsp;&nbsp;<a href="javascript:void(0);" onclick="BX.Sale.PaySystem.deleteObjectAndNextSiblings(this,'.intval($arConfig["BLOCK_LENGTH"]).',2);" style="border-bottom: 1px dashed; text-decoration: none;">'.GetMessage("SALE_HELPER_DELETE").'</a>';

				$wrapHtml .= '</td></tr>';
			break;

			default:
				$wrapHtml .=	'<tr>'.
									'<td style="'.$tdStyle.'" class="field-name"'.(($arConfig["TYPE"] == "MULTISELECT") ? ' valign="top"' : '').' width="40%" align="right"'.$titleIdAttribute.'>'.$title.'</td>'.
									'<td style="'.$tdStyle.'" valign="top" width="60%">'.
										$controlHtml.
									'</td>'.
								'</tr>';
		}

		return $wrapHtml;
	}

	public static function getOptionOrImportValues($optName, $importFuncName = false, $arFuncParams = array(), $siteId = "")
	{
		$arResult = array();

		if(trim($optName) !== '')
		{
			$optValue = COption::GetOptionString('sale', $optName, '', $siteId);
			$arOptValue = unserialize($optValue, ['allowed_classes' => false]);

			if(empty($arOptValue))
			{
				if($importFuncName !== false && is_callable($importFuncName))
				{
					$arResult = call_user_func_array($importFuncName, $arFuncParams);
					COption::SetOptionString('sale', $optName, serialize($arResult), false, $siteId);
				}
			}
			else
			{
				$arResult = $arOptValue;
			}
		}

		return $arResult;
	}

	private static function getShopLocationParams($siteId = false): array
	{
		$loc_diff = COption::GetOptionString('sale', 'ADDRESS_different_set', 'N');

		if ($loc_diff == "Y" && ($siteId !== false || defined('SITE_ID')))
		{
			if($siteId === false)
				$siteId = SITE_ID;

			$locId = COption::GetOptionString('sale', 'location', '', $siteId);
			$locZip = COption::GetOptionString('sale', 'location_zip', '', $siteId);
		}
		else
		{
			$locId = COption::GetOptionString('sale', 'location', '');
			$locZip = COption::GetOptionString('sale', 'location_zip', '');

			if($locId == '')
			{
				static $defSite = null;
				if (!isset($defSite))
					$defSite =  CSite::GetDefSite();

				if($defSite)
				{
					$locId = COption::GetOptionString('sale', 'location', '', $defSite);
					$locZip = COption::GetOptionString('sale', 'location_zip', '', $defSite);
				}
			}
		}

		if((string)$locId !== '')
		{
			$location = self::getLocationByIdHitCached($locId);

			if (is_array($location) && (int)$location['ID'])
			{
				$locId = $location['ID'];
			}
		}

		return [
			'ID' => $locId,
			'ZIP' => $locZip,
		];
	}

	public static function getShopLocationId($siteId)
	{
		static $shopLocationId = array();

		if(!isset($shopLocationId[$siteId]))
		{
			$locParams = self::getShopLocationParams($siteId);

			if(isset($locParams['ID']) && $locParams['ID'] <> '')
				$shopLocationId[$siteId] = $locParams['ID'];
		}

		return $shopLocationId[$siteId] ?? '';
	}

	public static function getShopLocationZIP()
	{
		static $shopLocationZip = '';

		if($shopLocationZip == '')
		{
			$locParams = self::getShopLocationParams();

			if(isset($locParams['ZIP']) && $locParams['ZIP'] <> '')
				$shopLocationZip = strval($locParams['ZIP']);
		}

		return $shopLocationZip;
	}

	public static function getShopLocation($siteId = false)
	{
		static $shopLocation = array();

		if(empty($shopLocation))
		{
			$shopLocationId = self::getShopLocationId($siteId);

			if(intval($shopLocationId) > 0)
				$shopLocation = CSaleLocation::GetByID($shopLocationId);
		}

		return $shopLocation;
	}

	public static function getCsvObject($filePath)
	{
		$csvFile = new CCSVData();
		$csvFile->LoadFile($filePath);
		$csvFile->SetFieldsType("R");
		$csvFile->SetFirstHeader(false);
		$csvFile->SetDelimiter(",");

		return $csvFile;
	}

	/**
	* Returns HTML code to show file (image or download link)
	* Similar to CFile::ShowFile but shows name of the file in the download link
	*
	* @param int $fileId - file id
	* @param array $arSize - width and height for image thumbnail
	* @return string
	*/
	public static function getFileInfo($fileId, $arSize = array("WIDTH" => 90, "HEIGHT" => 90))
	{
		$resultHTML = "";
		$arFile = CFile::GetFileArray($fileId);
		if ($arFile)
		{
			$is_image = CFile::IsImage($arFile["FILE_NAME"], $arFile["CONTENT_TYPE"]);
			if ($is_image)
				$resultHTML = CFile::ShowImage($arFile["ID"], $arSize["WIDTH"], $arSize["HEIGHT"], "border=0", $arFile["SRC"], true);
			else
				$resultHTML = '<a href="'.$arFile["SRC"].'">'.$arFile["ORIGINAL_NAME"].'</a>';
		}
		return $resultHTML;
	}

	public static function getIblockPropInfo($value, $propData, $arSize = array("WIDTH" => 90, "HEIGHT" => 90))
	{
		$res = "";

		if ($propData["MULTIPLE"] == "Y")
		{
			$arVal = array();
			if (!is_array($value))
			{
				if (mb_strpos($value, ",") !== false)
					$arVal = explode(",", $value);
				else
					$arVal[] = $value;
			}
			else
				$arVal = $value;

			if (count($arVal) > 0)
			{
				foreach ($arVal as $key => $val)
				{
					if ($propData["PROPERTY_TYPE"] == "F")
					{
						if ($res <> '')
							$res .= "<br/> ".CSaleHelper::getFileInfo(trim($val), $arSize);
						else
							$res = CSaleHelper::getFileInfo(trim($val), $arSize);
					}
					else
					{
						if ($res <> '')
							$res .= ", ".$val;
						else
							$res = $val;
					}
				}
			}
		}
		else
		{
			if ($propData["PROPERTY_TYPE"] == "F")
				$res = CSaleHelper::getFileInfo($value, $arSize);
			else
				$res = $value;
		}

		return $res;
	}

	public static function getLocationByIdHitCached($id)
	{
		static $result = array();

		if(!isset($result[$id]))
			$result[$id] = CSaleLocation::GetByIDForLegacyDelivery($id);

		return $result[$id];
	}
}

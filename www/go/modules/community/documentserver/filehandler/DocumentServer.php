<?php

namespace go\modules\community\documentserver\filehandler;

/**
 * Opens office documents in the editor of the document server
 */
class DocumentServer implements \GO\Files\Filehandler\FilehandlerInterface
{
    /**
     * @var string[]
     */
    //private $supportedExtensions = array("docx", "xlsx", "csv", "pptx", "txt");
    private $supportedExtensions = array('doc', "docx", "dotx", 'xls', "xlsx","xlst", "csv", 'ppt', "pptx", "potx", "txt", "ods", "ots", "odt", "ott", "rtf", "txt", "odp", "otp", 'pdf');

    /**
     * @param \GO\Files\Model\File $file
     * @return bool
     */
    public function isDefault(\GO\Files\Model\File $file)
    {
        return in_array(strtolower($file->extension), $this->supportedExtensions);
    }

    /**
     * @return string
     */
    public function getName()
    {
        return 'GroupOffice Docs';
    }

    /**
     * @param \GO\Files\Model\File $file
     * @return bool
     */
    public function fileIsSupported(\GO\Files\Model\File $file)
    {
        return in_array(strtolower($file->extension), $this->supportedExtensions);
    }

    /**
     * @return string
     */
    public function getIconCls()
    {
        return 'documentserver-icon';
    }

    /**
     * @param \GO\Files\Model\File $file
     * @return string
     */
    public function getHandler(\GO\Files\Model\File $file)
    {
        return 'go.modules.community.documentserver.edit(' . $file->id . ');';
    }
}
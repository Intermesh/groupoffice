<?php

namespace go\modules\community\documentserver\model;

class Document
{
    const SPREADSHEET_EXTENSIONS = [
        ".xls", ".xlsx", ".xlsm",
        ".xlt", ".xltx", ".xltm",
        ".ods", ".fods", ".ots", ".csv"
    ];

    const PRESENTATION_EXTENSION = [
        ".pps", ".ppsx", ".ppsm",
        ".ppt", ".pptx", ".pptm",
        ".pot", ".potx", ".potm",
        ".odp", ".fodp", ".otp"
    ];

    const DOCUMENT_EXTENSION = [
        ".doc", ".docx", ".docm",
        ".dot", ".dotx", ".dotm",
        ".odt", ".fodt", ".ott", ".rtf", ".txt",
        ".html", ".htm", ".mht",
        ".pdf", ".djvu", ".fb2", ".epub", ".xps"
    ];

    /**
     * Formats the editor may open for editing.
     *
     * The legacy binary formats .doc, .xls and .ppt are deliberately absent: the document server
     * reads them, but its converter cannot write them back. A save ends in the converter logging
     * "rollback to save changes to ooxml ... formatTo=doc" and exiting with -80, which reaches
     * CallbackController as error -3. Listing them here would let a user edit a document that can
     * never be saved. They still open read-only, because canEditDocument() then returns false.
     */
    const EDIT_EXTENSIONS = [
    	".docx", ".dotx", ".xlsx",".xlst", ".csv", ".pptx", ".potx", ".txt", ".ods", ".ots", ".odt", ".ott", ".rtf", ".txt", ".odp", ".otp"
    ];

    /**
     * @param \GO\Files\Model\File $fileRecord
     * @return string
     */
    public static function getDocumentType(\GO\Files\Model\File $fileRecord)
    {
        $ext = strtolower('.' . $fileRecord->extension);
        if (in_array($ext, static::DOCUMENT_EXTENSION)) {
            return "word";
        }

        if (in_array($ext, static::SPREADSHEET_EXTENSIONS)) {
            return "cell";
        }

        if (in_array($ext, static::PRESENTATION_EXTENSION)) {
            return "slide";
        }

        return '';
    }

    /**
     * @param \GO\Files\Model\File $fileRecord
     * @return bool
     */
    public static function canEditDocument(\GO\Files\Model\File $fileRecord)
    {
        return in_array(strtolower('.' . $fileRecord->extension), static::EDIT_EXTENSIONS);
    }
}
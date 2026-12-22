<?php

namespace go\modules\community\documentserver\model;

use go\modules\community\files\service\FileInfo;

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
     * @param FileInfo $file
     * @return string
     */
    public static function getDocumentType(FileInfo $file)
    {
        return static::documentTypeForExtension($file->extension());
    }

    /**
     * The editor that opens a file with this extension
     *
     * @param string $extension In lower case, without the dot
     * @return string "word", "cell", "slide", or "" when the document server can't open it
     */
    public static function documentTypeForExtension(string $extension): string
    {
        $ext = '.' . $extension;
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
     * @param FileInfo $file
     * @return bool
     */
    public static function canEditDocument(FileInfo $file)
    {
        return in_array('.' . $file->extension(), static::EDIT_EXTENSIONS);
    }
}
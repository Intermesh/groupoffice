<?php

namespace go\modules\community\documentserver\mcp;

use GO\Base\Model\Acl;
use go\modules\community\documentserver\agent\AgentError;
use go\modules\community\documentserver\agent\Images;
use go\modules\community\documentserver\agent\Operations;
use go\modules\community\mcp\tool\ToolError;

/**
 * Change a text document and comment on it, as tracked changes by the assistant
 */
class EditDocument extends DocumentTool
{
	public function getName(): string
	{
		return 'document_edit';
	}

	public function getTitle(): string
	{
		return 'Suggest changes in a document';
	}

	public function getDescription(): string
	{
		return 'Change a text document: its text, paragraphs, headings, lists, formatting, links, images and tables, and '
			. 'comment on it or reply to comments. Every change is a tracked change with you as author, which '
			. 'the user can accept or reject. When the user has the document open in the editor of GroupOffice, the '
			. 'changes appear there at once. When nobody has it open, they are saved in a new version of the file (docx '
			. 'and odt), and only when all operations succeed. It\'s refused while only other people have it open. '
			. 'Call document_read first: "paragraph", "table" and "after" are the "index" of its '
			. 'elements, and "find" must occur exactly once in that paragraph, also counting text of tracked deletions. '
			. 'Rows and columns of a table count from 0, like its "rows" in document_read. To change text in a table cell, '
			. 'give replaceText, addComment, formatText or addLink the table as "paragraph" and the cell with "row" and "column". '
			. 'Deleted text, paragraphs and rows stay in document_read until the user accepts the deletion. '
			. 'Don\'t change text that is already a tracked change. Operations run in order and stop at the '
			. 'first error. Indexes refer to the document as it was before this call, so when you insert paragraphs, '
			. 'put the operations with the highest index first.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'fileId' => ['type' => 'string', 'description' => 'ID of the file, from files_list'],
				'operations' => [
					'type' => 'array',
					'minItems' => 1,
					'maxItems' => Operations::MAX_OPERATIONS,
					'items' => [
						'oneOf' => [
							[
								'type' => 'object',
								'description' => 'Replace text within one paragraph or table cell. An empty "replace" deletes the text.',
								'properties' => [
									'type' => ['const' => 'replaceText'],
									'paragraph' => ['type' => 'integer', 'minimum' => 0],
									'find' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Operations::MAX_FIND_LENGTH],
									'replace' => ['type' => 'string', 'maxLength' => Operations::MAX_TEXT_LENGTH],
									'row' => ['type' => 'integer', 'minimum' => 0, 'description' => 'With "column": the row of the cell when "paragraph" is a table'],
									'column' => ['type' => 'integer', 'minimum' => 0, 'description' => 'With "row": the cell in the row']
								],
								'required' => ['type', 'paragraph', 'find', 'replace'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Insert paragraphs after an element, or at the start with "after": -1. Each line becomes a paragraph, '
									. 'with the "style" and in the "list" when given. The lines of one operation are one list: numbers continue.',
								'properties' => [
									'type' => ['const' => 'insertParagraphs'],
									'after' => ['type' => 'integer', 'minimum' => -1],
									'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Operations::MAX_TEXT_LENGTH],
									'style' => ['type' => 'string', 'enum' => Operations::STYLES],
									'list' => ['type' => 'string', 'enum' => Operations::LISTS]
								],
								'required' => ['type', 'after', 'text'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Delete "count" paragraphs from "paragraph" on, with their paragraph marks. Not tables: delete their rows.',
								'properties' => [
									'type' => ['const' => 'deleteParagraphs'],
									'paragraph' => ['type' => 'integer', 'minimum' => 0],
									'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => Operations::MAX_TABLE_ROWS, 'default' => 1]
								],
								'required' => ['type', 'paragraph'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Give "count" paragraphs from "paragraph" on a style, like a heading. To make existing paragraphs a '
									. 'list, delete them and insert them again with "list".',
								'properties' => [
									'type' => ['const' => 'formatParagraphs'],
									'paragraph' => ['type' => 'integer', 'minimum' => 0],
									'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => Operations::MAX_TABLE_ROWS, 'default' => 1],
									'style' => ['type' => 'string', 'enum' => Operations::STYLES]
								],
								'required' => ['type', 'paragraph', 'style'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Make the text "find" in a paragraph or table cell bold, italic, underlined or struck out, or with false '
									. 'not. Give at least one of them.',
								'properties' => [
									'type' => ['const' => 'formatText'],
									'paragraph' => ['type' => 'integer', 'minimum' => 0],
									'find' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Operations::MAX_FIND_LENGTH],
									'bold' => ['type' => 'boolean'],
									'italic' => ['type' => 'boolean'],
									'underline' => ['type' => 'boolean'],
									'strikeout' => ['type' => 'boolean'],
									'row' => ['type' => 'integer', 'minimum' => 0, 'description' => 'With "column": the row of the cell when "paragraph" is a table'],
									'column' => ['type' => 'integer', 'minimum' => 0, 'description' => 'With "row": the cell in the row']
								],
								'required' => ['type', 'paragraph', 'find'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Make the text "find" in a paragraph or table cell a link to a web address (http or https) or an '
									. 'e-mail address (mailto:). It\'s tracked as replacing the text with the link.',
								'properties' => [
									'type' => ['const' => 'addLink'],
									'paragraph' => ['type' => 'integer', 'minimum' => 0],
									'find' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Operations::MAX_FIND_LENGTH],
									'url' => ['type' => 'string', 'maxLength' => Operations::MAX_URL_LENGTH],
									'row' => ['type' => 'integer', 'minimum' => 0, 'description' => 'With "column": the row of the cell when "paragraph" is a table'],
									'column' => ['type' => 'integer', 'minimum' => 0, 'description' => 'With "row": the cell in the row']
								],
								'required' => ['type', 'paragraph', 'find', 'url'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Reply to a comment.',
								'properties' => [
									'type' => ['const' => 'replyComment'],
									'comment' => ['type' => 'string', 'description' => 'The "id" of the comment from document_read'],
									'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Operations::MAX_TEXT_LENGTH]
								],
								'required' => ['type', 'comment', 'text'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Mark a comment as resolved, or with "solved": false as open again.',
								'properties' => [
									'type' => ['const' => 'resolveComment'],
									'comment' => ['type' => 'string', 'description' => 'The "id" of the comment from document_read'],
									'solved' => ['type' => 'boolean', 'default' => true]
								],
								'required' => ['type', 'comment'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Comment on a paragraph or table cell, or on the text "find" in it.',
								'properties' => [
									'type' => ['const' => 'addComment'],
									'paragraph' => ['type' => 'integer', 'minimum' => 0],
									'find' => ['type' => 'string', 'maxLength' => Operations::MAX_FIND_LENGTH],
									'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Operations::MAX_TEXT_LENGTH],
									'row' => ['type' => 'integer', 'minimum' => 0, 'description' => 'With "column": the row of the cell when "paragraph" is a table'],
									'column' => ['type' => 'integer', 'minimum' => 0, 'description' => 'With "row": the cell in the row']
								],
								'required' => ['type', 'paragraph', 'text'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Insert an image in a paragraph of its own after an element, or at the start with "after": -1. '
									. 'The image must be a PNG, JPEG, GIF or BMP file in GroupOffice of at most ' . (Images::MAX_BYTES / 1024 / 1024) . ' MB: '
									. 'save it with create_blob and files_upload first and use its fileId. "width" is in millimetres; without it the '
									. 'image keeps its size, up to the width of the text. The document server may ignore "description".',
								'properties' => [
									'type' => ['const' => 'insertImage'],
									'after' => ['type' => 'integer', 'minimum' => -1],
									'fileId' => ['type' => 'string', 'description' => 'ID of the image file, from files_list or files_upload'],
									'width' => ['type' => 'integer', 'minimum' => Operations::MIN_IMAGE_WIDTH, 'maximum' => Operations::MAX_IMAGE_WIDTH],
									'description' => ['type' => 'string', 'maxLength' => Operations::MAX_DESCRIPTION_LENGTH, 'description' => 'Alternative text'],
								],
								'required' => ['type', 'after', 'fileId'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Insert a table after an element, or at the start with "after": -1. It gets as many columns as the longest row. '
									. 'With "header" the first row is a bold header row.',
								'properties' => [
									'type' => ['const' => 'insertTable'],
									'after' => ['type' => 'integer', 'minimum' => -1],
									'rows' => [
										'type' => 'array',
										'minItems' => 1,
										'maxItems' => Operations::MAX_TABLE_ROWS,
										'description' => 'The rows, each a list of the text of its cells. Lines in a cell become paragraphs.',
										'items' => [
											'type' => 'array',
											'minItems' => 1,
											'maxItems' => Operations::MAX_TABLE_COLUMNS,
											'items' => ['type' => 'string', 'maxLength' => Operations::MAX_CELL_LENGTH]
										]
									],
									'header' => ['type' => 'boolean']
								],
								'required' => ['type', 'after', 'rows'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Insert rows in a table after a row, or before the first row with "after": -1. The new rows get the cells '
									. 'of the row next to them; give at most that many cells.',
								'properties' => [
									'type' => ['const' => 'insertTableRows'],
									'table' => ['type' => 'integer', 'minimum' => 0],
									'after' => ['type' => 'integer', 'minimum' => -1],
									'rows' => [
										'type' => 'array',
										'minItems' => 1,
										'maxItems' => Operations::MAX_TABLE_ROWS,
										'description' => 'The rows, each a list of the text of its cells. Lines in a cell become paragraphs.',
										'items' => [
											'type' => 'array',
											'minItems' => 1,
											'maxItems' => Operations::MAX_TABLE_COLUMNS,
											'items' => ['type' => 'string', 'maxLength' => Operations::MAX_CELL_LENGTH]
										]
									],
								],
								'required' => ['type', 'table', 'after', 'rows'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Delete "count" rows of a table, from "row" on.',
								'properties' => [
									'type' => ['const' => 'deleteTableRows'],
									'table' => ['type' => 'integer', 'minimum' => 0],
									'row' => ['type' => 'integer', 'minimum' => 0],
									'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => Operations::MAX_TABLE_ROWS, 'default' => 1]
								],
								'required' => ['type', 'table', 'row'],
								'additionalProperties' => false
							],
							[
								'type' => 'object',
								'description' => 'Put text in an empty table cell. Change text in a cell that isn\'t empty with replaceText.',
								'properties' => [
									'type' => ['const' => 'setTableCell'],
									'table' => ['type' => 'integer', 'minimum' => 0],
									'row' => ['type' => 'integer', 'minimum' => 0],
									'column' => ['type' => 'integer', 'minimum' => 0],
									'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Operations::MAX_CELL_LENGTH]
								],
								'required' => ['type', 'table', 'row', 'column', 'text'],
								'additionalProperties' => false
							]
						]
					]
				]
			],
			'required' => ['fileId', 'operations'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	/**
	 * Changes are tracked changes that the user accepts or rejects
	 */
	public function isDestructive(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		$this->checkKey(true);
		$file = self::document($arguments['fileId'] ?? null, Acl::WRITE_PERMISSION);

		$operations = $arguments['operations'] ?? null;
		if (!is_array($operations)) {
			throw new ToolError('"operations" must be a list of operations');
		}

		try {
			return $this->agent()->edit($file, $operations);
		} catch (AgentError $e) {
			throw new ToolError($e->getMessage());
		}
	}
}

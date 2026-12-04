/**
 * Does a job of the user's AI assistant in a text document: read it, or make changes and comments
 *
 * Used by the editor plugin (code.js, through callCommand, where it gets the job from Asc.scope) and by the Document
 * Builder script that GroupOffice makes for documents that nobody has open (agent/BuilderJob.php, where it
 * gets the job from the script). It can only use the Api of the document server and the job: the editor runs it on its
 * own.
 *
 * The operations are data and are checked again here. Nothing of a job is run as code.
 *
 * @param {object} [job] {kind: "read"|"edit", label, authorId, operations, viewMode, allowPlainTracking}
 * @return {string} JSON: {ok, data} for reading, {ok, applied, changed, plainTracking, error} for changes
 */
function goAssistantRunJob(job) {
	job = job || Asc.scope.assistantJob;
	var doc = Api.GetDocument();
	// Whether tracked changes are made without an author, see track()
	var plainTracking = false;
	// Whether the document tracks changes itself, which stays so
	var tracksChanges = doc.IsTrackRevisions ? !!doc.IsTrackRevisions() : false;

	/**
	 * Euro-Office (9.3) gives the author of SetAssistantTrackRevisions an incomplete colour: two of the three variants
	 * of a user colour. Its editor then fails as soon as it shows a change of the assistant, reports an error and
	 * closes the document. ONLYOFFICE registers a complete colour. Without the colour, the editor gives the assistant a
	 * complete colour of its own, like any other author. Only this editor is affected: the colour is registered where
	 * the changes are made.
	 *
	 * Up to 9.3.1 the function that registers it has a minified name, so it's found by its code: one argument and two
	 * colours rgb(8, 145, 178). From 9.3.8 it's AscCommon.setUserColorById, which registers a light and a dark colour
	 * but no normal one. It's left out for the assistant, whose user id starts with "uid-".
	 */
	function guardAuthorColor() {
		if (typeof AscCommon === "undefined" || !AscCommon || AscCommon.goAssistantColorGuard) {
			return;
		}
		AscCommon.goAssistantColorGuard = true;

		var setUserColor = AscCommon.setUserColorById;
		if (typeof setUserColor === "function" && String(setUserColor).indexOf("Normal") === -1) {
			AscCommon.setUserColorById = function (userId) {
				if (typeof userId === "string" && userId.indexOf("uid-") === 0) {
					return;
				}
				return setUserColor.apply(this, arguments);
			};
		}

		for (var key in AscCommon) {
			var fn;
			try {
				fn = AscCommon[key];
			} catch (e) {
				continue;
			}
			if (typeof fn === "function" && fn.length === 1) {
				var code = String(fn);
				if (code.indexOf("(8,145,178,255)") !== -1 && code.split("new ").length === 3) {
					AscCommon[key] = function () {
					};
				}
			}
		}
	}

	/**
	 * Track the changes as the assistant's. The Document Builder of Euro-Office can't
	 * (SetAssistantTrackRevisions fails), so there they're tracked without an author when the job allows it, and
	 * GroupOffice adds the author to the saved file.
	 */
	function track(on) {
		if (!plainTracking) {
			try {
				if (on) {
					guardAuthorColor();
				}
				doc.SetAssistantTrackRevisions(on, job.label);
				return;
			} catch (e) {
				if (!job.allowPlainTracking || !on) {
					throw e;
				}
				plainTracking = true;
			}
		}
		doc.SetTrackRevisions(on || tracksChanges);
	}

	function text(el) {
		return el && el.GetText ? String(el.GetText()).replace(/\r?\n$/, "").replace(/\r\n/g, "\n") : "";
	}

	/**
	 * The text of the cells of a table, a list of rows. Lines in a cell are its paragraphs.
	 */
	function tableRows(table) {
		var rows = [];
		for (var r = 0; r < table.GetRowsCount(); r++) {
			var row = table.GetRow(r), cells = [];
			for (var c = 0; c < row.GetCellsCount(); c++) {
				cells.push(cellText(row.GetCell(c)));
			}
			rows.push(cells);
		}
		return rows;
	}

	function cellText(cell) {
		var content = cell.GetContent(), lines = [];
		for (var i = 0; i < content.GetElementsCount(); i++) {
			var el = content.GetElement(i);
			lines.push(el.GetClassType() === "paragraph" ? text(el) : "[" + el.GetClassType() + "]");
		}
		// The text of a paragraph in a cell ends with a tab, except in the last cell of a row
		return lines.join("\n").replace(/\t$/, "");
	}

	function read() {
		var elements = [];
		for (var i = 0; i < doc.GetElementsCount(); i++) {
			var el = doc.GetElement(i);
			var type = el.GetClassType();
			var element = {index: i, type: type, text: type === "paragraph" ? text(el) : ""};
			var drawings = type === "paragraph" && el.GetAllDrawingObjects ? el.GetAllDrawingObjects().length : 0;
			if (drawings) {
				element.images = drawings;
			}
			if (type === "paragraph") {
				var style = el.GetStyle ? el.GetStyle() : null;
				if (style && style.GetName() !== "Normal") {
					element.style = style.GetName();
				}
				var numbering = el.GetNumbering ? el.GetNumbering() : null;
				if (numbering) {
					element.listLevel = numbering.GetLevelIndex();
				}
			}
			if (type === "table") {
				element.rows = tableRows(el);
			}
			elements.push(element);
		}

		var comments = [];
		var all = doc.GetAllComments ? doc.GetAllComments() : [];
		for (var c = 0; c < all.length; c++) {
			var replies = [];
			for (var rr = 0; rr < all[c].GetRepliesCount(); rr++) {
				var reply = all[c].GetReply(rr);
				replies.push({author: reply.GetAuthorName(), text: reply.GetText()});
			}
			comments.push({
				id: all[c].GetId ? all[c].GetId() : null,
				author: all[c].GetAuthorName(),
				text: all[c].GetText(),
				quote: all[c].GetQuoteText ? all[c].GetQuoteText() : null,
				solved: !!all[c].IsSolved(),
				replies: replies
			});
		}

		var revisions = [];
		var report = doc.GetReviewReport ? doc.GetReviewReport() : {};
		for (var author in report) {
			if (!Object.prototype.hasOwnProperty.call(report, author) || !Array.isArray(report[author])) {
				continue;
			}
			for (var r = 0; r < report[author].length; r++) {
				var item = report[author][r];
				revisions.push({
					author: author,
					type: typeof item.Type === "string" ? item.Type : null,
					text: typeof item.Value === "string" ? item.Value : null
				});
			}
		}

		return {markdown: doc.ToMarkdown ? doc.ToMarkdown() : null, elements: elements, comments: comments, revisions: revisions};
	}

	function paragraph(index) {
		if (typeof index !== "number" || index < 0 || index >= doc.GetElementsCount()) {
			throw "Paragraph " + index + " doesn't exist. Read the document again.";
		}
		var el = doc.GetElement(index);
		if (el.GetClassType() !== "paragraph") {
			throw "Element " + index + " isn't a paragraph.";
		}
		return el;
	}

	function table(index) {
		if (typeof index !== "number" || index < 0 || index >= doc.GetElementsCount()) {
			throw "Table " + index + " doesn't exist. Read the document again.";
		}
		var el = doc.GetElement(index);
		if (el.GetClassType() !== "table") {
			throw "Element " + index + " isn't a table.";
		}
		return el;
	}

	function tableRow(t, index, row) {
		if (typeof row !== "number" || row < 0 || row >= t.GetRowsCount()) {
			throw "Row " + row + " of table " + index + " doesn't exist. Read the document again.";
		}
		return t.GetRow(row);
	}

	function tableCell(index, row, column) {
		var r = tableRow(table(index), index, row);
		if (typeof column !== "number" || column < 0 || column >= r.GetCellsCount()) {
			throw "Cell " + column + " of row " + row + " of table " + index + " doesn't exist. Read the document again.";
		}
		return r.GetCell(column);
	}

	/**
	 * The paragraph of an operation, or the table cell when it has a row and column
	 */
	function textTarget(op) {
		return typeof op.row === "number" ? tableCell(op.paragraph, op.row, op.column) : paragraph(op.paragraph);
	}

	function where(op) {
		return typeof op.row === "number" ? "cell " + op.column + " of row " + op.row + " of table " + op.paragraph :
			"paragraph " + op.paragraph;
	}

	function find(el, op, search) {
		var ranges = el.Search(search, true) || [];
		if (ranges.length !== 1) {
			throw (ranges.length ? "The text is found " + ranges.length + " times" : "The text isn't found") +
				" in " + where(op) + ". Read the document again.";
		}
		return ranges[0];
	}

	/**
	 * Put text in an empty cell. Lines become paragraphs.
	 */
	function fillCell(cell, value) {
		if (value === "") {
			return;
		}
		var content = cell.GetContent();
		var lines = value.split("\n");
		content.GetElement(0).AddText(lines[0]);
		for (var l = 1; l < lines.length; l++) {
			content.Push(newParagraph(lines[l]));
		}
	}

	function fillRow(row, cells) {
		if (cells.length > row.GetCellsCount()) {
			throw "A row has " + cells.length + " cells, but the table has " + row.GetCellsCount() + " in that row.";
		}
		for (var c = 0; c < cells.length; c++) {
			fillCell(row.GetCell(c), cells[c]);
		}
	}

	function checkAfter(after) {
		if (after < -1 || after >= doc.GetElementsCount()) {
			throw "Element " + after + " doesn't exist. Read the document again.";
		}
	}

	/**
	 * Delete paragraphs with their paragraph marks, as a tracked change: the range from the start of the first to the
	 * start of the paragraph after the last, or from the end of the paragraph before the first when the last is the
	 * last paragraph of the document.
	 */
	function deleteParagraphs(op) {
		var last = op.paragraph + op.count - 1;
		for (var i = op.paragraph; i <= last; i++) {
			paragraph(i);
		}
		var count = doc.GetElementsCount(), range;
		var next = last + 1 < count ? doc.GetElement(last + 1) : null;
		var previous = op.paragraph > 0 ? doc.GetElement(op.paragraph - 1) : null;
		if (next && next.GetClassType() === "paragraph") {
			range = doc.GetElement(op.paragraph).GetRange().ExpandTo(next.GetRange(0, 0));
		} else if (previous && previous.GetClassType() === "paragraph") {
			var end = text(previous).length;
			range = previous.GetRange(end, end).ExpandTo(doc.GetElement(last).GetRange());
		} else {
			throw "Paragraph " + op.paragraph + " can't be deleted, because it is between tables or at the edge of the document.";
		}
		if (!range || !range.Delete()) {
			throw "Paragraph " + op.paragraph + " couldn't be deleted.";
		}
	}

	/**
	 * A paragraph style of the document by its name. GetStyle() returns the default style for a name it doesn't know.
	 */
	function namedStyle(name) {
		var style = doc.GetStyle(name);
		return style && style.GetName() === name ? style : null;
	}

	function paragraphStyle(name) {
		var style = namedStyle(name);
		if (!style) {
			throw "The document has no style \"" + name + "\".";
		}
		return style;
	}

	/**
	 * Give new paragraphs a style and make them a list. One numbering for all, so numbers continue.
	 */
	function formatParagraphs(paragraphs, op) {
		var style = op.style ? paragraphStyle(op.style) : null;
		var level = op.list === "bullet" || op.list === "numbered" ? doc.CreateNumbering(op.list).GetLevel(0) : null;
		for (var i = 0; i < paragraphs.length; i++) {
			if (style) {
				paragraphs[i].SetStyle(style);
			}
			if (level) {
				paragraphs[i].SetNumbering(level);
			}
		}
	}

	function newTable(op) {
		var columns = 0;
		for (var r = 0; r < op.rows.length; r++) {
			columns = Math.max(columns, op.rows[r].length);
		}
		var t = Api.CreateTable(columns, op.rows.length);
		var style = namedStyle("Table Grid");
		if (style) {
			t.SetStyle(style);
		}
		// As wide as the text
		if (typeof t.SetWidth === "function") {
			t.SetWidth("percent", 100);
		}
		t.SetTableLook(false, op.header, false, false, false, false);
		for (r = 0; r < op.rows.length; r++) {
			fillRow(t.GetRow(r), op.rows[r]);
		}
		if (op.header) {
			var bold = Api.CreateTextPr();
			bold.SetBold(true);
			t.GetRow(0).SetTextPr(bold);
		}
		return t;
	}

	// An image of GroupOffice, see agent/Images.php. Never a URL, which the editor would download.
	var IMAGE_SRC = /^data:image\/(png|jpeg|gif|bmp);base64,[A-Za-z0-9+\/]+={0,2}$/;

	function imageParagraph(op) {
		if (typeof op.src !== "string" || !IMAGE_SRC.test(op.src) || typeof op.widthEmu !== "number" || op.widthEmu < 1 ||
			typeof op.heightEmu !== "number" || op.heightEmu < 1) {
			throw "The image is invalid.";
		}
		var image = Api.CreateImage(op.src, Math.round(op.widthEmu), Math.round(op.heightEmu));
		// Only the Document Builder of ONLYOFFICE has it
		if (typeof op.description === "string" && op.description !== "" && typeof image.SetDescription === "function") {
			image.SetDescription(op.description);
		}
		var p = Api.CreateParagraph();
		p.AddDrawing(image);
		return p;
	}

	function newParagraph(value) {
		var p = Api.CreateParagraph();
		p.AddText(value);
		return p;
	}

	if (job.kind === "read") {
		return JSON.stringify({ok: true, data: read()});
	}

	var applied = 0, changed = false;
	try {
		for (var o = 0; o < job.operations.length; o++) {
			var op = job.operations[o];
			if (op.type === "replyComment" || op.type === "resolveComment") {
				var comment = typeof op.comment === "string" && op.comment !== "" ? doc.GetCommentById(op.comment) : null;
				if (!comment || comment.GetId() !== op.comment) {
					throw "Comment " + op.comment + " doesn't exist. Read the document again.";
				}
				if (op.type === "replyComment") {
					if (!comment.AddReply(op.text, job.label, job.authorId)) {
						throw "The reply couldn't be added.";
					}
				} else {
					comment.SetSolved(op.solved);
				}
			} else if (op.type === "addComment") {
				var target = textTarget(op);
				var range = op.find ? find(target, op, op.find) : (typeof op.row === "number" ? target.GetContent().GetRange() : target);
				if (!Api.AddComment(range, op.text, job.label, job.authorId)) {
					throw "The comment couldn't be added.";
				}
			} else {
				if (job.viewMode) {
					throw "The document is open read-only in the editor.";
				}
				track(true);
				try {
					if (op.type === "replaceText") {
						var found = find(textTarget(op), op, op.find);
						found.Delete();
						if (op.replace !== "") {
							found.AddText(op.replace, "after");
						}
					} else if (op.type === "insertParagraphs") {
						var lines = op.text.split("\n");
						var position = op.after + 1;
						checkAfter(op.after);
						var added = [];
						for (var l = 0; l < lines.length; l++) {
							added.push(newParagraph(lines[l]));
						}
						formatParagraphs(added, op);
						for (l = 0; l < added.length; l++) {
							doc.AddElement(position + l, added[l]);
						}
					} else if (op.type === "insertImage") {
						checkAfter(op.after);
						doc.AddElement(op.after + 1, imageParagraph(op));
					} else if (op.type === "formatParagraphs") {
						// Through a range, which the editor tracks like a style that a person sets. Setting it on the
						// paragraph isn't tracked.
						var styled = paragraphStyle(op.style);
						for (var f = op.paragraph; f < op.paragraph + op.count; f++) {
							if (!paragraph(f).GetRange().SetStyle(styled)) {
								throw "The style couldn't be set on paragraph " + f + ".";
							}
						}
					} else if (op.type === "formatText") {
						var formatRange = find(textTarget(op), op, op.find);
						var properties = ["bold", "italic", "underline", "strikeout"];
						var setters = {bold: "SetBold", italic: "SetItalic", underline: "SetUnderline", strikeout: "SetStrikeout"};
						for (var pr = 0; pr < properties.length; pr++) {
							if (typeof op[properties[pr]] === "boolean") {
								formatRange[setters[properties[pr]]](op[properties[pr]]);
							}
						}
					} else if (op.type === "addLink") {
						if (typeof op.url !== "string" || !/^(https?:\/\/|mailto:)/i.test(op.url)) {
							throw "The link is invalid.";
						}
						// The editor tracks a link on text as inserted text without deleting the text, so rejecting it
						// would remove the text. Instead a copy of the text becomes the link and the text is deleted.
						var linked = find(textTarget(op), op, op.find);
						var length = linked.GetText().length;
						var start = linked.GetStartPos();
						linked.AddText(linked.GetText(), "after");
						// Positions in the document, which the link doesn't change. The copy is at the end of the range,
						// which can have a position more than the text between the text and its copy.
						var total = linked.GetEndPos() - linked.GetStartPos();
						var copy = linked.GetRange(total - length, total);
						var original = linked.GetRange(0, length);
						if (!copy || !original || linked.GetStartPos() !== start || copy.GetText() !== original.GetText() ||
							!copy.AddHyperlink(op.url) || !original.Delete()) {
							throw "The link couldn't be added to the text in " + where(op) + ".";
						}
					} else if (op.type === "deleteParagraphs") {
						deleteParagraphs(op);
					} else if (op.type === "insertTable") {
						checkAfter(op.after);
						doc.AddElement(op.after + 1, newTable(op));
					} else if (op.type === "insertTableRows") {
						var t = table(op.table);
						var referenceRow = tableRow(t, op.table, op.after === -1 ? 0 : op.after);
						for (var check = 0; check < op.rows.length; check++) {
							if (op.rows[check].length > referenceRow.GetCellsCount()) {
								throw "A row has " + op.rows[check].length + " cells, but row " + referenceRow.GetIndex() + " of table " + op.table + " has " + referenceRow.GetCellsCount() + ".";
							}
						}
						var reference = referenceRow.GetCell(0);
						// Each row is added right next to the reference row: before the first row in order, after a row
						// the last one first
						for (var n = 0; n < op.rows.length; n++) {
							var rowIndex = op.after === -1 ? n : op.rows.length - 1 - n;
							fillRow(t.AddRow(reference, op.after === -1), op.rows[rowIndex]);
						}
					} else if (op.type === "deleteTableRows") {
						var dt = table(op.table);
						tableRow(dt, op.table, op.row + op.count - 1);
						for (var d = op.row + op.count - 1; d >= op.row; d--) {
							dt.RemoveRow(tableRow(dt, op.table, d).GetCell(0));
						}
					} else if (op.type === "setTableCell") {
						var cell = tableCell(op.table, op.row, op.column);
						if (cellText(cell) !== "") {
							throw "Cell " + op.column + " of row " + op.row + " of table " + op.table + " isn't empty: change its text with replaceText.";
						}
						fillCell(cell, op.text);
					} else {
						throw "Unknown operation.";
					}
				} finally {
					track(false);
				}
				changed = true;
			}
			applied++;
		}
	} catch (e) {
		return JSON.stringify({ok: false, applied: applied, changed: changed, plainTracking: plainTracking, error: String(e)});
	}
	return JSON.stringify({ok: true, applied: applied, changed: changed, plainTracking: plainTracking});
}

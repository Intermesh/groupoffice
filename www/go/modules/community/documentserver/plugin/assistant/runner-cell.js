/**
 * Does a job of the user's AI assistant in a spreadsheet: read cells and comments, or comment on cells
 *
 * Like runner.js for text documents: used by the editor plugin (code.js, through callCommand, where it gets the job
 * from Asc.scope) and by the Document Builder script for spreadsheets that nobody has open (agent/BuilderJob.php). It
 * can only use the Api of the document server and the job.
 *
 * Spreadsheets have no tracked changes, so the assistant doesn't change cells: it only comments on cells that have no
 * comment yet. It can't reply to comments or resolve them: the Api changes a copy of a comment, which isn't saved.
 *
 * The operations are data and are checked again here. Nothing of a job is run as code.
 *
 * @param {object} [job] {kind: "read"|"edit", label, authorId, operations, viewMode}. A read job has one operation
 *   "readCells" with the sheet and range to read and the most cells to return.
 * @return {string} JSON: {ok, data} for reading, {ok, applied, changed, error} for comments
 */
function goAssistantRunCellJob(job) {
	job = job || Asc.scope.assistantJob;

	function columnName(index) {
		var name = "";
		for (var n = index + 1; n > 0; n = Math.floor((n - 1) / 26)) {
			name = String.fromCharCode(65 + (n - 1) % 26) + name;
		}
		return name;
	}

	function cellName(row, column) {
		return columnName(column) + (row + 1);
	}

	/**
	 * A cell like "B3", as numbers from 0
	 */
	function parseCell(name) {
		var match = /^\$?([A-Z]{1,3})\$?([1-9][0-9]{0,6})$/.exec(String(name).toUpperCase());
		if (!match) {
			return null;
		}
		var column = 0;
		for (var i = 0; i < match[1].length; i++) {
			column = column * 26 + match[1].charCodeAt(i) - 64;
		}
		return {row: parseInt(match[2], 10) - 1, column: column - 1};
	}

	/**
	 * A range like "A1:D20" or "B3"
	 */
	function parseRange(name) {
		var parts = String(name).split(":");
		var start = parseCell(parts[0]), end = parts.length === 2 ? parseCell(parts[1]) : start;
		if (!start || !end || parts.length > 2) {
			throw "The range \"" + name + "\" isn't a range like A1:D20.";
		}
		return {
			r1: Math.min(start.row, end.row), c1: Math.min(start.column, end.column),
			r2: Math.max(start.row, end.row), c2: Math.max(start.column, end.column)
		};
	}

	function rangeName(area) {
		var start = cellName(area.r1, area.c1);
		return area.r1 === area.r2 && area.c1 === area.c2 ? start : start + ":" + cellName(area.r2, area.c2);
	}

	function sheet(name) {
		if (typeof name !== "string" || name === "") {
			return Api.GetActiveSheet();
		}
		var found = Api.GetSheet(name);
		if (!found || found.GetName() !== name) {
			throw "The sheet \"" + name + "\" doesn't exist. Read the spreadsheet again.";
		}
		return found;
	}

	function usedRange(s) {
		return s.GetUsedRange().GetAddress(false, false, "xlA1", false);
	}

	function cell(op) {
		var position = parseCell(op.cell);
		if (!position) {
			throw "The cell \"" + op.cell + "\" isn't a cell like B3.";
		}
		return sheet(op.sheet).GetRange(cellName(position.row, position.column));
	}

	/**
	 * The cell of a comment. The Api has no method for it, so it's read from the comment data of the editor.
	 */
	function commentCell(comment) {
		var data = comment.Comment;
		return data && typeof data.asc_getRow === "function" ? cellName(data.asc_getRow(), data.asc_getCol()) : null;
	}

	function comments() {
		var list = [], sheets = Api.GetSheets();
		for (var s = 0; s < sheets.length; s++) {
			var all = sheets[s].GetComments();
			for (var c = 0; c < all.length; c++) {
				var replies = [];
				for (var r = 0; r < all[c].GetRepliesCount(); r++) {
					var reply = all[c].GetReply(r);
					replies.push({author: reply.GetAuthorName(), text: reply.GetText()});
				}
				list.push({
					sheet: sheets[s].GetName(),
					cell: commentCell(all[c]),
					author: all[c].GetAuthorName(),
					text: all[c].GetText(),
					solved: !!all[c].IsSolved(),
					replies: replies
				});
			}
		}
		return list;
	}

	function grid(value) {
		return Array.isArray(value) ? value : [[value]];
	}

	function read(options) {
		var maxCells = typeof options.maxCells === "number" && options.maxCells > 0 ? options.maxCells : 5000;
		var s = sheet(options.sheet);
		var area = parseRange(options.range || usedRange(s));
		var columns = area.c2 - area.c1 + 1;
		if (columns > maxCells) {
			area.c2 = area.c1 + maxCells - 1;
			columns = maxCells;
		}
		var rows = Math.max(1, Math.floor(maxCells / columns));
		var next = null;
		if (area.r2 - area.r1 + 1 > rows) {
			next = {r1: area.r1 + rows, c1: area.c1, r2: area.r2, c2: area.c2};
			area.r2 = area.r1 + rows - 1;
		}

		var range = s.GetRange(rangeName(area));
		var values = grid(range.GetValue());
		var texts = grid(range.GetText());
		// The text that the cell shows, like a date or an amount, when it isn't the value
		var shown = {};
		// GetFormula() of a range returns the values, so it's asked per cell
		var formulas = {};
		for (var r = 0; r < values.length; r++) {
			for (var c = 0; c < values[r].length; c++) {
				var name = cellName(area.r1 + r, area.c1 + c);
				if (texts[r] && typeof texts[r][c] === "string" && texts[r][c] !== values[r][c]) {
					shown[name] = texts[r][c];
				}
				if (values[r][c] === "") {
					continue;
				}
				var formula = s.GetRangeByNumber(area.r1 + r, area.c1 + c).GetFormula();
				if (typeof formula === "string" && formula.charAt(0) === "=") {
					formulas[name] = "=" + formula.substring(1).replace(/^\s+/, "");
				}
			}
		}

		var sheets = [], all = Api.GetSheets();
		for (var i = 0; i < all.length; i++) {
			sheets.push({name: all[i].GetName(), usedRange: usedRange(all[i])});
		}

		return {
			sheets: sheets,
			sheet: s.GetName(),
			range: rangeName(area),
			values: values,
			shown: shown,
			formulas: formulas,
			nextRange: next ? rangeName(next) : null,
			comments: comments()
		};
	}

	if (job.kind === "read") {
		try {
			return JSON.stringify({ok: true, data: read(job.operations[0] || {})});
		} catch (e) {
			return JSON.stringify({ok: false, error: String(e)});
		}
	}

	var applied = 0;
	try {
		for (var o = 0; o < job.operations.length; o++) {
			var op = job.operations[o];
			if (op.type !== "addComment") {
				throw "Unknown operation.";
			}
			var target = cell(op);
			if (target.GetComment()) {
				throw "Cell " + op.cell + " already has a comment. Comment on a cell next to it.";
			}
			if (!target.AddComment(op.text, job.label)) {
				throw "The comment couldn't be added to cell " + op.cell + ".";
			}
			applied++;
		}
	} catch (e) {
		return JSON.stringify({ok: false, applied: applied, changed: false, error: String(e)});
	}
	return JSON.stringify({ok: true, applied: applied, changed: false});
}

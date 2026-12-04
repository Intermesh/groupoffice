/**
 * Does a job of the user's AI assistant in a presentation: read the slides, their notes and the comments, or comment
 * on a slide
 *
 * Like runner.js for text documents: used by the editor plugin (code.js, through callCommand, where it gets the job
 * from Asc.scope) and by the Document Builder script for presentations that nobody has open (agent/BuilderJob.php). It
 * can only use the Api of the document server and the job.
 *
 * Presentations have no tracked changes, so the assistant doesn't change slides: it only comments.
 *
 * The operations are data and are checked again here. Nothing of a job is run as code.
 *
 * @param {object} [job] {kind: "read"|"edit", label, authorId, operations, viewMode}
 * @return {string} JSON: {ok, data} for reading, {ok, applied, changed, error} for comments
 */
function goAssistantRunSlideJob(job) {
	job = job || Asc.scope.assistantJob;
	var presentation = Api.GetPresentation();

	function text(content) {
		return content && content.GetText ? String(content.GetText()).replace(/\r\n/g, "\n").replace(/\s+$/, "") : "";
	}

	function tableRows(table) {
		var rows = [];
		try {
			for (var r = 0; r < table.GetRowsCount(); r++) {
				var row = table.GetRow(r), cells = [];
				for (var c = 0; c < row.GetCellsCount(); c++) {
					cells.push(text(row.GetCell(c).GetContent()));
				}
				rows.push(cells);
			}
		} catch (e) {
			// A table that the Api can't read
		}
		return rows;
	}

	function read() {
		var slides = [];
		for (var i = 0; i < presentation.GetSlidesCount(); i++) {
			var slide = presentation.GetSlideByIndex(i);
			var shapes = [], all = slide.GetAllShapes();
			for (var s = 0; s < all.length; s++) {
				var shapeText = text(all[s].GetDocContent());
				if (shapeText !== "") {
					shapes.push({name: all[s].GetName ? all[s].GetName() : null, text: shapeText});
				}
			}
			var tables = [], allTables = slide.GetAllTables ? slide.GetAllTables() : [];
			for (var t = 0; t < allTables.length; t++) {
				tables.push(tableRows(allTables[t]));
			}
			var notesPage = slide.GetNotesPage();
			var notesShape = notesPage && notesPage.GetBodyShape ? notesPage.GetBodyShape() : null;
			var entry = {index: i, shapes: shapes};
			if (tables.length) {
				entry.tables = tables;
			}
			var notes = notesShape ? text(notesShape.GetDocContent()) : "";
			if (notes !== "") {
				entry.notes = notes;
			}
			slides.push(entry);
		}

		var comments = [], allComments = presentation.GetAllComments();
		for (var c = 0; c < allComments.length; c++) {
			var replies = [];
			for (var r = 0; r < allComments[c].GetRepliesCount(); r++) {
				var reply = allComments[c].GetReply(r);
				replies.push({author: reply.GetAuthorName(), text: reply.GetText()});
			}
			comments.push({
				author: allComments[c].GetAuthorName(),
				text: allComments[c].GetText(),
				solved: !!allComments[c].IsSolved(),
				replies: replies
			});
		}

		return {slides: slides, comments: comments};
	}

	if (job.kind === "read") {
		try {
			return JSON.stringify({ok: true, data: read()});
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
			if (typeof op.slide !== "number" || op.slide < 0 || op.slide >= presentation.GetSlidesCount()) {
				throw "Slide " + op.slide + " doesn't exist. Read the presentation again.";
			}
			// At the top left of the slide
			if (!presentation.GetSlideByIndex(op.slide).AddComment(0, 0, op.text, job.label, job.authorId)) {
				throw "The comment couldn't be added to slide " + op.slide + ".";
			}
			applied++;
		}
	} catch (e) {
		return JSON.stringify({ok: false, applied: applied, changed: false, error: String(e)});
	}
	return JSON.stringify({ok: true, applied: applied, changed: false});
}

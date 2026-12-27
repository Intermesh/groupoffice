/**
 * GroupOffice assistant plugin
 *
 * Runs in the editor of the user, in a sandbox without an origin (see Module::pageAssistant()): the plugin library runs
 * code that the editor sends. The GroupOffice editor page (window.top) passes it the jobs of the user's AI assistant. The plugin makes the changes as tracked changes and the comments under the name of
 * the assistant, and returns the result to the page. In spreadsheets and presentations, which have no tracked changes,
 * it only reads and comments.
 *
 * The operations are data. They are passed to the editor in Asc.scope and checked again here. Nothing of a job is ever
 * run as code.
 */
(function (window) {
	"use strict";

	// The origin of the URL of this page, which is the origin of GroupOffice. The page itself has none in its sandbox.
	var origin = window.location.origin;

	function post(message) {
		window.top.postMessage(message, origin);
	}

	function announce() {
		var info = window.Asc.plugin.info || {};
		post({goAssistant: "ready", editorType: info.editorType || null, isViewMode: !!info.isViewMode});
	}

	window.Asc.plugin.init = function () {
		announce();
	};

	window.Asc.plugin.button = function () {
	};

	/**
	 * Per editor type: the operations, and the function that does the job (runner.js, runner-cell.js, runner-slide.js)
	 */
	var EDITORS = {
		word: {
			operations: {
				replaceText: true, insertParagraphs: true, addComment: true, insertImage: true, insertTable: true,
				insertTableRows: true, deleteTableRows: true, setTableCell: true, deleteParagraphs: true,
				formatParagraphs: true, formatText: true, addLink: true, replyComment: true, resolveComment: true
			},
			run: goAssistantRunJob
		},
		cell: {
			operations: {readCells: true, addComment: true},
			run: goAssistantRunCellJob
		},
		slide: {
			operations: {addComment: true},
			run: goAssistantRunSlideJob
		}
	};

	function editor() {
		var info = window.Asc.plugin.info || {};
		return Object.prototype.hasOwnProperty.call(EDITORS, info.editorType) ? EDITORS[info.editorType] : null;
	}

	function isValidJob(job) {
		if (!job || typeof job.id !== "string" || (job.kind !== "read" && job.kind !== "edit") ||
			typeof job.label !== "string" || typeof job.authorId !== "string" || !Array.isArray(job.operations)) {
			return false;
		}
		var operations = editor() ? editor().operations : {};
		for (var i = 0; i < job.operations.length; i++) {
			if (!job.operations[i] || !Object.prototype.hasOwnProperty.call(operations, job.operations[i].type)) {
				return false;
			}
		}
		return true;
	}

	window.addEventListener("message", function (e) {
		// Only the GroupOffice page that contains the editor, not the editor, its macros or other plugins
		if (e.source !== window.top || e.origin !== origin || !e.data) {
			return;
		}

		if (e.data.goAssistant === "probe") {
			announce();
			return;
		}

		var job = e.data.goAssistantJob;
		if (!job) {
			return;
		}
		if (!isValidJob(job)) {
			post({goAssistant: "result", id: job && typeof job.id === "string" ? job.id : null, result: {ok: false, error: "Invalid job"}});
			return;
		}

		var info = window.Asc.plugin.info || {};
		Asc.scope.assistantJob = {
			kind: job.kind,
			label: job.label,
			authorId: job.authorId,
			operations: job.operations,
			viewMode: !!info.isViewMode,
			// The editor names the assistant as author, see runner.js
			allowPlainTracking: false
		};
		window.Asc.plugin.callCommand(editor().run, false, true, function (result) {
			var parsed;
			try {
				parsed = JSON.parse(result);
			} catch (err) {
				parsed = {ok: false, error: "The editor returned no result"};
			}
			post({goAssistant: "result", id: job.id, result: parsed});
		});
	});
})(window);

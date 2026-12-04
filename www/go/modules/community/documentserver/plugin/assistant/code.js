/**
 * GroupOffice assistant plugin
 *
 * Runs in the editor of the user. The GroupOffice editor page (window.top, the same origin as this plugin) passes it the
 * jobs of the user's AI assistant. The plugin makes the changes as tracked changes and the comments under the name of
 * the assistant, and returns the result to the page.
 *
 * The operations are data. They are passed to the editor in Asc.scope and checked again here. Nothing of a job is ever
 * run as code.
 */
(function (window) {
	"use strict";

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

	var OPERATIONS = {
		replaceText: true, insertParagraphs: true, addComment: true, insertImage: true, insertTable: true, insertTableRows: true,
		deleteTableRows: true, setTableCell: true, deleteParagraphs: true,
		formatParagraphs: true, formatText: true, addLink: true, replyComment: true, resolveComment: true
	};

	function isValidJob(job) {
		if (!job || typeof job.id !== "string" || (job.kind !== "read" && job.kind !== "edit") ||
			typeof job.label !== "string" || typeof job.authorId !== "string" || !Array.isArray(job.operations)) {
			return false;
		}
		for (var i = 0; i < job.operations.length; i++) {
			if (!job.operations[i] || !OPERATIONS[job.operations[i].type]) {
				return false;
			}
		}
		return true;
	}

	window.addEventListener("message", function (e) {
		// Only the GroupOffice page that contains the editor. Macros and other plugins run in other origins.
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
		window.Asc.plugin.callCommand(goAssistantRunJob, false, true, function (result) {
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

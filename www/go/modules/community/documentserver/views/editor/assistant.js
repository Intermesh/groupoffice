/**
 * Passes the jobs of the user's AI assistant to the assistant plugin in the editor, see plugin/assistant/code.js
 *
 * The page learns about new jobs through server-sent events, or by polling when those aren't available. It claims a
 * job for this tab, lets the plugin do it, and stores the result.
 *
 * The plugin runs in a sandbox without an origin, so this page can't tell it from another frame in the editor, like a
 * macro. Whatever answers gets the job and gives the result: it's a job for this document, which the editor and its
 * scripts can read and change anyway. Nothing else of GroupOffice goes to the frame, and nothing of the result is run.
 */
(function () {
	"use strict";

	var config = window.goAssistantConfig;
	if (!config || !window.fetch || !window.crypto) {
		return;
	}

	var tabId = Array.prototype.map.call(window.crypto.getRandomValues(new Uint8Array(16)), function (b) {
		return ("0" + b.toString(16)).slice(-2);
	}).join("");

	var plugin = null;
	var busy = false;
	var again = false;
	var pending = null;

	/**
	 * Whether a window is a frame in the editor frame of this page, like the plugin
	 */
	function isEditorFrame(win) {
		try {
			return !!win && win.parent !== win && win.parent.parent === window;
		} catch (e) {
			return false;
		}
	}

	function jmap(method, args) {
		return fetch(config.apiUrl, {
			method: "POST",
			credentials: "same-origin",
			headers: {"Content-Type": "application/json", "X-CSRF-Token": config.csrfToken},
			body: JSON.stringify([[method, args, "c1"]])
		}).then(function (response) {
			if (!response.ok) {
				throw new Error("HTTP " + response.status);
			}
			return response.json();
		}).then(function (responses) {
			var r = responses[0];
			if (!r || r[0] === "error") {
				throw new Error(r && r[1] && r[1].message ? r[1].message : "JMAP error");
			}
			return r[1];
		});
	}

	function runInPlugin(job) {
		return new Promise(function (resolve) {
			var timer = setTimeout(function () {
				pending = null;
				resolve({ok: false, error: "The editor didn't respond"});
			}, Math.min(config.timeout, typeof job.timeout === "number" ? job.timeout : config.timeout) * 1000);
			pending = {
				id: job.id, resolve: function (result) {
					clearTimeout(timer);
					pending = null;
					resolve(result);
				}
			};
			// The sandbox of the plugin has no origin to send to
			plugin.postMessage({goAssistantJob: job}, "*");
		});
	}

	function check() {
		if (!plugin) {
			return;
		}
		if (busy) {
			again = true;
			return;
		}
		busy = true;
		again = false;

		jmap("DocumentAgentJob/claim", {fileId: config.fileId, tabId: tabId}).then(function (response) {
			var job = response.job;
			if (!job) {
				return false;
			}
			var run = String(job.fileId) === String(config.fileId)
				? runInPlugin(job)
				: Promise.resolve({ok: false, error: "Wrong document"});
			return run.then(function (result) {
				return jmap("DocumentAgentJob/complete", {id: job.id, tabId: tabId, result: result});
			}).then(function () {
				return true;
			});
		}).catch(function (e) {
			console.warn("Assistant: " + e.message);
			return false;
		}).then(function (didJob) {
			busy = false;
			// Look for another job
			if (didJob || again) {
				check();
			}
		});
	}

	/**
	 * Make this document the active item of the user again when the tab is shown, so the assistant knows which document
	 * "this document" is. Another item that the user opened in GroupOffice replaced it meanwhile.
	 */
	function setActiveItem() {
		if (config.activeItem && document.visibilityState === "visible") {
			jmap("User/setActiveItem", config.activeItem).catch(function () {
				// The editor works without it
			});
		}
	}
	document.addEventListener("visibilitychange", setActiveItem);
	window.addEventListener("focus", setActiveItem);

	window.addEventListener("message", function (e) {
		// "null" is the origin of the sandbox of the plugin
		if (e.origin !== "null" || !e.data || typeof e.data.goAssistant !== "string") {
			return;
		}
		if (e.data.goAssistant === "ready" && isEditorFrame(e.source)) {
			plugin = e.source;
			check();
		} else if (e.data.goAssistant === "result" && e.source === plugin && pending && e.data.id === pending.id) {
			pending.resolve(e.data.result && typeof e.data.result === "object" ? e.data.result : {ok: false, error: "Invalid result"});
		}
	});

	// Ask the plugin to announce itself, in case it started before this page listened
	var probe = setInterval(function () {
		if (plugin) {
			clearInterval(probe);
			return;
		}
		var frame = document.querySelector("iframe[name=frameEditor]");
		if (!frame || !frame.contentWindow) {
			return;
		}
		for (var i = 0; i < frame.contentWindow.frames.length; i++) {
			frame.contentWindow.frames[i].postMessage({goAssistant: "probe"}, "*");
		}
	}, 2000);

	var poll = null;
	function startPolling(seconds) {
		if (poll) {
			clearInterval(poll);
		}
		poll = setInterval(check, seconds * 1000);
	}

	if (window.EventSource && config.sseUrl) {
		var events = new EventSource(config.sseUrl + "?types=DocumentAgentJob");
		events.addEventListener("state", check);
		events.onerror = function () {
			if (events.readyState === EventSource.CLOSED) {
				startPolling(3);
			}
		};
		// In case an event is missed. Without APCu the server only looks for changes every 20 seconds.
		startPolling(10);
	} else {
		startPolling(3);
	}
})();

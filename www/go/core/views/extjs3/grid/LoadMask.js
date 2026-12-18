/**
 * Load mask of a grid that shows rows of blank placeholders while the grid loads, like the List and Table of GOUI
 *
 * - A load of other rows, like the first load or a load after a filter changed, hides the rows and shows placeholders.
 * - Loading more rows when scrolling down adds a few placeholders below the rows.
 * - A reload of the same rows, like Store.reload(), a reload after a change on the server or the load of
 *   GO.deleteItems(), shows the mask, so the rows and the selection stay visible.
 *
 * Every grid gets it when it has a load mask. Turn the placeholders off with the grid config "loadingSkeleton: false".
 * The placeholders use the .goui-skeleton style of GOUI.
 */
go.grid.LoadMask = Ext.extend(Ext.LoadMask, {

	/**
	 * @type {Ext.grid.GridPanel}
	 */
	grid: null,

	skeletonEl: null,

	/**
	 * The query of the last load that replaced the rows, to tell a reload of the same rows from a load of other rows
	 */
	lastQuery: null,

	onBeforeLoad: function(store, options) {
		if(this.disabled) {
			return;
		}

		options = options || {};

		const append = !!options.add,
			view = this.grid.getView(),
			query = append ? this.lastQuery : this.getQuery(options);

		if(!append) {
			this.lastQuery = query;
		}

		if(!view || !view.scroller || (!append && this.store.getCount() > 0 && query === this.lastLoadedQuery)) {
			go.grid.LoadMask.superclass.onBeforeLoad.call(this);
			return;
		}

		this.showSkeleton(view, append);
	},

	/**
	 * Show the mask, like Ext.LoadMask
	 */
	show: function() {
		go.grid.LoadMask.superclass.onBeforeLoad.call(this);
	},

	onLoad: function() {
		this.lastLoadedQuery = this.lastQuery;
		this.hideSkeleton();
		go.grid.LoadMask.superclass.onLoad.call(this);
	},

	destroy: function() {
		this.hideSkeleton();
		go.grid.LoadMask.superclass.destroy.call(this);
	},

	/**
	 * The parameters, filter and sort of a load, without the number of rows and the parameters of a delete
	 * (options.deleteParams, set by GO.deleteItems()), so a delete counts as a reload of the same rows
	 *
	 * @param {object} options The options of Store.load()
	 * @return {string}
	 */
	getQuery: function(options) {
		const params = Ext.apply({}, options.params, this.store.baseParams);
		delete params.limit;
		(options.deleteParams || []).forEach(function(name) {
			delete params[name];
		});

		return JSON.stringify({params: params, sort: this.store.sortInfo || null});
	},

	/**
	 * Show the rows of blank placeholders
	 *
	 * @param {Ext.grid.GridView} view
	 * @param {boolean} append Add a few placeholders below the rows instead of replacing the rows
	 */
	showSkeleton: function(view, append) {
		if(this.skeletonEl) {
			return;
		}

		const scroller = view.scroller;

		if(!append) {
			// the rows of the previous load and the empty text
			scroller.addClass("skeleton-loading");
			scroller.dom.scrollTop = 0;
		}

		this.skeletonEl = this.renderSkeleton(view, append ? 3 : this.getSkeletonRowCount(scroller));
		scroller.dom.append(this.skeletonEl);
	},

	/**
	 * Remove the rows of blank placeholders
	 */
	hideSkeleton: function() {
		const view = this.grid.getView();
		if(view && view.scroller) {
			view.scroller.removeClass("skeleton-loading");
		}

		if(this.skeletonEl) {
			this.skeletonEl.remove();
			this.skeletonEl = null;
		}
	},

	/**
	 * The number of placeholder rows: enough to fill the visible part of the grid
	 *
	 * @param {Ext.Element} scroller
	 * @return {number}
	 */
	getSkeletonRowCount: function(scroller) {
		const height = scroller.dom.clientHeight || 400;
		return Math.min(20, Math.max(3, Math.ceil(height / 48)));
	},

	/**
	 * Render a table with a placeholder in each column that is visible and wide enough for one
	 *
	 * @param {Ext.grid.GridView} view
	 * @param {number} count The number of rows
	 * @return {HTMLElement}
	 */
	renderSkeleton: function(view, count) {
		const cm = this.grid.getColumnModel(),
			table = document.createElement("table"),
			colgroup = document.createElement("colgroup"),
			tbody = document.createElement("tbody"),
			columns = [];

		for(let i = 0, l = cm.getColumnCount(); i < l; i++) {
			if(cm.isHidden(i)) {
				continue;
			}
			const width = cm.getColumnWidth(i),
				col = document.createElement("col");

			col.setAttribute("width", width);
			colgroup.append(col);

			// no placeholder in a checkbox, icon or action column
			columns.push(!cm.isFixed(i) && width >= 48);
		}

		for(let i = 0; i < count; i++) {
			const tr = document.createElement("tr");
			columns.forEach(function(hasBar) {
				const td = document.createElement("td");
				if(hasBar) {
					const bar = document.createElement("div");
					bar.className = "bar";
					td.append(bar);
				}
				tr.append(td);
			});
			tbody.append(tr);
		}

		tbody.className = "goui-skeleton";
		table.className = "go-grid-skeleton";
		table.setAttribute("width", view.getTotalWidth());
		table.setAttribute("aria-hidden", "true");
		table.append(colgroup, tbody);

		return table;
	}
});

/**
 * Show rows of blank placeholders instead of the mask while the grid loads, see go.grid.LoadMask
 */
Ext.grid.GridPanel.prototype.loadingSkeleton = true;

(function() {
	const initEvents = Ext.grid.GridPanel.prototype.initEvents,
		reconfigure = Ext.grid.GridPanel.prototype.reconfigure;

	/**
	 * Replace the load mask that Ext.grid.GridPanel created with go.grid.LoadMask
	 */
	function useSkeletonMask(grid) {
		if(!grid.loadingSkeleton || !(grid.loadMask instanceof Ext.LoadMask) || grid.loadMask instanceof go.grid.LoadMask) {
			return;
		}

		const mask = grid.loadMask;
		mask.destroy();

		grid.loadMask = new go.grid.LoadMask(grid.bwrap, {
			store: grid.store,
			grid: grid,
			msg: mask.msg,
			msgCls: mask.msgCls,
			disabled: mask.disabled
		});
	}

	Ext.override(Ext.grid.GridPanel, {
		initEvents: function() {
			initEvents.apply(this, arguments);
			useSkeletonMask(this);
		},

		reconfigure: function() {
			reconfigure.apply(this, arguments);
			useSkeletonMask(this);
		}
	});
})();

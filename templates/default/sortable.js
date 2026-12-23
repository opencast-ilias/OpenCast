/**
 * Drag'n'Drop sortation of the rows (tr.xoctSortable with data-id) of a legacy table, e.g. the metadata
 * fields and the permission templates in the plugin configuration.
 *
 * ILIAS 10 no longer ships jQuery UI, so this uses the native HTML5 drag and drop instead of
 * jQuery UI's sortable(), see #587 and #628.
 */
var xoctSortable = {

	base_link: '',
	dragged: null,

	init: function (base_link) {
		xoctSortable.base_link = base_link;
		document.querySelectorAll('div.ilTableOuter table tbody tr.xoctSortable').forEach(function (row) {
			row.setAttribute('draggable', 'true');
			row.style.cursor = 'move';
			row.addEventListener('dragstart', xoctSortable.dragStart);
			row.addEventListener('dragover', xoctSortable.dragOver);
			row.addEventListener('drop', xoctSortable.drop);
			row.addEventListener('dragend', xoctSortable.dragEnd);
		});
	},

	dragStart: function (e) {
		xoctSortable.dragged = this;
		this.style.opacity = '0.5';
		e.dataTransfer.effectAllowed = 'move';
		// Firefox only starts dragging if some data is set
		e.dataTransfer.setData('text/plain', this.getAttribute('data-id') || '');
	},

	dragOver: function (e) {
		var dragged = xoctSortable.dragged;
		if (!dragged || dragged === this || dragged.parentNode !== this.parentNode) {
			return;
		}
		e.preventDefault();
		e.dataTransfer.dropEffect = 'move';
		var box = this.getBoundingClientRect();
		var after = (e.clientY - box.top) > (box.height / 2);
		this.parentNode.insertBefore(dragged, after ? this.nextSibling : this);
	},

	drop: function (e) {
		e.preventDefault();
	},

	dragEnd: function () {
		this.style.opacity = '';
		var tbody = this.parentNode;
		xoctSortable.dragged = null;
		xoctSortable.reSort(tbody);
	},

	reSort: function (tbody) {
		var body = new URLSearchParams();
		tbody.querySelectorAll('tr.xoctSortable').forEach(function (row) {
			body.append('ids[]', row.getAttribute('data-id'));
		});

		var overlay = (window.il && il.Opencast && il.Opencast.UI) ? il.Opencast.UI.waitOverlay : null;
		if (overlay) {
			overlay.show();
		}
		fetch(xoctSortable.base_link, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		}).finally(function () {
			if (overlay) {
				overlay.hide();
			}
		});
	}
};

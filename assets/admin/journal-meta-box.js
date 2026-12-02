/**
 * Journal editorial box: tabs, and source rows that can be added and removed.
 * Plain JavaScript. Without it every group of fields stays visible.
 */
( function () {
	'use strict';

	var root = document.querySelector( '[data-lunara-jmb]' );
	if ( ! root ) {
		return;
	}

	var STORAGE_KEY = 'lunaraJournalMetaBoxTab';
	var tabs = Array.prototype.slice.call( root.querySelectorAll( '[data-lunara-jmb-tab]' ) );
	var panels = Array.prototype.slice.call( root.querySelectorAll( '[data-lunara-jmb-panel]' ) );

	function remember( tabId ) {
		try {
			window.sessionStorage.setItem( STORAGE_KEY, tabId );
		} catch ( error ) {
			// Storage can be blocked. The tab then resets on reload.
		}
	}

	function remembered() {
		try {
			return window.sessionStorage.getItem( STORAGE_KEY );
		} catch ( error ) {
			return null;
		}
	}

	function showTab( tabId, moveFocus ) {
		var known = tabs.some( function ( tab ) {
			return tab.getAttribute( 'data-lunara-jmb-tab' ) === tabId;
		} );
		if ( ! known ) {
			return;
		}
		tabs.forEach( function ( tab ) {
			var active = tab.getAttribute( 'data-lunara-jmb-tab' ) === tabId;
			tab.classList.toggle( 'is-active', active );
			tab.setAttribute( 'aria-selected', active ? 'true' : 'false' );
			tab.setAttribute( 'tabindex', active ? '0' : '-1' );
			if ( active && moveFocus ) {
				tab.focus();
			}
		} );
		panels.forEach( function ( panel ) {
			panel.hidden = panel.getAttribute( 'data-lunara-jmb-panel' ) !== tabId;
		} );
		remember( tabId );
	}

	if ( tabs.length && panels.length ) {
		root.classList.add( 'is-enhanced' );
		tabs.forEach( function ( tab, index ) {
			tab.addEventListener( 'click', function () {
				showTab( tab.getAttribute( 'data-lunara-jmb-tab' ), false );
			} );
			tab.addEventListener( 'keydown', function ( event ) {
				var step = 'ArrowRight' === event.key ? 1 : ( 'ArrowLeft' === event.key ? -1 : 0 );
				if ( ! step ) {
					return;
				}
				event.preventDefault();
				var next = tabs[ ( index + step + tabs.length ) % tabs.length ];
				showTab( next.getAttribute( 'data-lunara-jmb-tab' ), true );
			} );
		} );
		// Read the remembered tab first. Showing the first tab overwrites it.
		var lastTab = remembered();
		showTab( tabs[ 0 ].getAttribute( 'data-lunara-jmb-tab' ), false );
		showTab( lastTab, false );
	}

	var sources = root.querySelector( '[data-lunara-jmb-sources]' );
	if ( ! sources ) {
		return;
	}

	var rows = sources.querySelector( '[data-lunara-jmb-source-rows]' );
	var template = sources.querySelector( '[data-lunara-jmb-source-template]' );
	var addButton = sources.querySelector( '[data-lunara-jmb-add-source]' );
	var maxRows = parseInt( sources.getAttribute( 'data-max-rows' ), 10 ) || 6;
	var sequence = 0;

	function rowCount() {
		return rows.querySelectorAll( '[data-lunara-jmb-source]' ).length;
	}

	function refresh() {
		Array.prototype.forEach.call( rows.querySelectorAll( '[data-lunara-jmb-source]' ), function ( row, index ) {
			var number = row.querySelector( '[data-lunara-jmb-source-number]' );
			if ( number ) {
				number.textContent = String( index + 1 );
			}
		} );
		if ( addButton ) {
			addButton.disabled = rowCount() >= maxRows;
		}
	}

	function replaceToken( element, attribute, key ) {
		var value = element.getAttribute( attribute );
		if ( value && value.indexOf( '__INDEX__' ) !== -1 ) {
			element.setAttribute( attribute, value.replace( /__INDEX__/g, key ) );
		}
	}

	function addRow() {
		if ( ! rows || ! template || rowCount() >= maxRows ) {
			return;
		}
		// Each new row needs its own key, so two rows never share a field name.
		sequence += 1;
		var key = 'new' + sequence;
		var holder = document.createElement( 'div' );
		holder.innerHTML = template.innerHTML;
		var row = holder.querySelector( '[data-lunara-jmb-source]' );
		if ( ! row ) {
			return;
		}
		Array.prototype.forEach.call( row.querySelectorAll( '[name], [id], [for]' ), function ( element ) {
			replaceToken( element, 'name', key );
			replaceToken( element, 'id', key );
			replaceToken( element, 'for', key );
		} );
		rows.appendChild( row );
		refresh();
		var first = row.querySelector( 'input, textarea, select' );
		if ( first ) {
			first.focus();
		}
	}

	if ( addButton ) {
		addButton.addEventListener( 'click', addRow );
	}

	rows.addEventListener( 'click', function ( event ) {
		var button = event.target && event.target.closest ? event.target.closest( '[data-lunara-jmb-remove-source]' ) : null;
		if ( ! button ) {
			return;
		}
		var row = button.closest( '[data-lunara-jmb-source]' );
		if ( row && row.parentNode ) {
			row.parentNode.removeChild( row );
			refresh();
			if ( addButton ) {
				addButton.focus();
			}
		}
	} );

	refresh();
}() );

/**
 * Classic editor: the "Check reasoning" meta box. Reads the content from TinyMCE or the text
 * area, and offers the selected text as an alternative to the whole post.
 *
 * @package BetweenArguments
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var shared = window.betweenargumentsPanel;

	function editor() {
		var mce = window.tinymce && window.tinymce.get ? window.tinymce.get( 'content' ) : null;
		return mce && ! mce.isHidden() ? mce : null;
	}

	function read() {
		var mce = editor();
		var html = '';
		var selected = '';
		if ( mce ) {
			html = mce.getContent();
			selected = mce.selection ? mce.selection.getContent( { format: 'text' } ) : '';
		} else {
			var area = document.getElementById( 'content' );
			if ( area ) {
				html = window.switchEditors && window.switchEditors.wpautop ? window.switchEditors.wpautop( area.value ) : area.value;
				selected = area.selectionEnd > area.selectionStart ? area.value.slice( area.selectionStart, area.selectionEnd ) : '';
			}
		}
		var postText = shared.htmlToText( html );
		var selection = shared.normalize( selected );
		return {
			postText: postText,
			selection: selection && selection !== postText ? { text: selection, label: __( 'Selected text', 'betweenarguments' ) } : null,
		};
	}

	function Classic() {
		var pair = useState( read );
		useEffect( function () {
			var timer = window.setInterval( function () {
				var next = read();
				pair[ 1 ]( function ( current ) {
					var sameSelection = ( current.selection && current.selection.text ) === ( next.selection && next.selection.text );
					return current.postText === next.postText && sameSelection ? current : next;
				} );
			}, 1000 );
			return function () {
				window.clearInterval( timer );
			};
		}, [] );
		return el( shared.Panel, { postText: pair[ 0 ].postText, selection: pair[ 0 ].selection } );
	}

	function mount() {
		var root = document.getElementById( 'betweenarguments-classic' );
		if ( ! root ) {
			return;
		}
		if ( wp.element.createRoot ) {
			wp.element.createRoot( root ).render( el( Classic ) );
		} else {
			wp.element.render( el( Classic ), root );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', mount );
	} else {
		mount();
	}
} )( window.wp );

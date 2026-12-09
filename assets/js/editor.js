/**
 * Block editor: the "Check reasoning" sidebar and pre-publish panel.
 *
 * @package BetweenArguments
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useMemo = wp.element.useMemo;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var useSelect = wp.data.useSelect;
	var shared = window.betweenargumentsPanel;
	var editorApi = wp.editor && wp.editor.PluginSidebar ? wp.editor : wp.editPost;
	var PluginSidebar = editorApi.PluginSidebar;
	var PluginSidebarMoreMenuItem = editorApi.PluginSidebarMoreMenuItem;
	var PluginPrePublishPanel = ( wp.editor && wp.editor.PluginPrePublishPanel ) || wp.editPost.PluginPrePublishPanel;

	var icon = el(
		'svg',
		{ xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24', width: 24, height: 24, 'aria-hidden': 'true', focusable: 'false' },
		el( 'circle', { cx: 10.5, cy: 10.5, r: 5.5, fill: 'none', stroke: 'currentColor', strokeWidth: 2 } ),
		el( 'path', { d: 'm14.5 14.5 5 5', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round' } ),
		el( 'circle', { cx: 10.5, cy: 10.5, r: 1.6, fill: 'currentColor' } )
	);

	/**
	 * Post text (title excluded, content reduced to readable text) and the selected blocks.
	 *
	 * @return {Object} { postText, selection }.
	 */
	function useTexts() {
		var data = useSelect( function ( select ) {
			var blockEditor = select( 'core/block-editor' );
			var multi = blockEditor.getMultiSelectedBlockClientIds();
			var single = blockEditor.getSelectedBlockClientId();
			var ids = multi.length ? multi : single ? [ single ] : [];
			return {
				content: select( 'core/editor' ).getEditedPostContent(),
				blocks: ids.length ? blockEditor.getBlocksByClientId( ids ) : [],
			};
		}, [] );

		var postText = useMemo(
			function () {
				return shared.htmlToText( data.content );
			},
			[ data.content ]
		);
		var selection = useMemo(
			function () {
				var blocks = data.blocks.filter( Boolean );
				if ( ! blocks.length ) {
					return null;
				}
				var text = shared.htmlToText( wp.blocks.serialize( blocks ) );
				if ( ! text || text === postText ) {
					return null;
				}
				return {
					text: text,
					label: blocks.length > 1
						? sprintf( /* translators: %d: number of blocks. */ __( 'Selected blocks (%d)', 'betweenarguments' ), blocks.length )
						: __( 'Selected block', 'betweenarguments' ),
				};
			},
			[ data.blocks, postText ]
		);
		return { postText: postText, selection: selection };
	}

	function SidebarPanel() {
		var texts = useTexts();
		return el( 'div', { className: 'betweenarguments-sidebar' }, el( shared.Panel, { postText: texts.postText, selection: texts.selection } ) );
	}

	function PrePublish() {
		var texts = useTexts();
		return el( shared.Panel, { postText: texts.postText, selection: null, compact: true } );
	}

	function Plugin() {
		var title = __( 'Check reasoning', 'betweenarguments' );
		return el(
			wp.element.Fragment,
			null,
			el( PluginSidebarMoreMenuItem, { target: 'betweenarguments', icon: icon }, title ),
			el( PluginSidebar, { name: 'betweenarguments', title: title, icon: icon }, el( SidebarPanel ) ),
			el( PluginPrePublishPanel, { title: title, initialOpen: false, icon: icon, className: 'betweenarguments-prepublish' }, el( PrePublish ) )
		);
	}

	wp.plugins.registerPlugin( 'betweenarguments', { render: Plugin, icon: icon } );
} )( window.wp );

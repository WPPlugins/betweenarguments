/**
 * Comments screen: the "Check reasoning" row action without a page reload, and the visible queue
 * with a countdown. While this page is open it advances the queue itself; otherwise WP-Cron does.
 *
 * @package BetweenArguments
 */
( function ( wp, config ) {
	'use strict';

	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var apiFetch = wp.apiFetch;
	var box = document.getElementById( 'betweenarguments-queue' );
	if ( ! box ) {
		return;
	}
	config = config || {};

	var state = {};
	try {
		state = JSON.parse( box.getAttribute( 'data-state' ) || '{}' );
	} catch ( e ) {
		state = {};
	}
	var waitUntil = 0;
	var running = false;
	var timer = null;
	var ticker = null;

	function clock( seconds ) {
		seconds = Math.max( 0, Math.ceil( seconds ) );
		var m = Math.floor( seconds / 60 );
		var s = seconds % 60;
		return m + ':' + ( s < 10 ? '0' : '' ) + s;
	}

	function visible() {
		return Array.prototype.map.call( document.querySelectorAll( '.betweenarguments-cell[data-comment-id]' ), function ( cell ) {
			return parseInt( cell.getAttribute( 'data-comment-id' ), 10 );
		} );
	}

	function replaceCells( cells ) {
		Object.keys( cells || {} ).forEach( function ( id ) {
			var cell = document.querySelector( '.betweenarguments-cell[data-comment-id="' + parseInt( id, 10 ) + '"]' );
			if ( ! cell ) {
				return;
			}
			var open = cell.querySelector( 'details[open]' );
			var template = document.createElement( 'template' );
			// The HTML comes from the plugin's own REST route, which escapes every value.
			template.innerHTML = cells[ id ];
			var fresh = template.content.firstElementChild;
			if ( fresh ) {
				if ( open && fresh.querySelector( 'details' ) ) {
					fresh.querySelector( 'details' ).open = true;
				}
				cell.replaceWith( fresh );
			}
		} );
	}

	function el( tag, attrs, text ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			node.setAttribute( key, attrs[ key ] );
		} );
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	function link( href, text, external ) {
		var a = el( 'a', { href: href }, text );
		if ( external ) {
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
			a.appendChild( el( 'span', { class: 'screen-reader-text' }, ' ' + __( '(opens in a new tab)', 'betweenarguments' ) ) );
		}
		return a;
	}

	function render() {
		var line = box.querySelector( '.betweenarguments-queue__line' );
		var timerLine = box.querySelector( '.betweenarguments-queue__timer' );
		var hint = box.querySelector( '.betweenarguments-queue__hint' );
		var actions = box.querySelector( '.betweenarguments-queue__actions' );
		var queued = state.queued || 0;

		box.hidden = ! queued && ! state.paused && ! state.reconnect;
		var offline = state.connected === false;
		box.className = 'notice betweenarguments-queue ' + ( state.paused || state.reconnect || ( offline && queued ) ? 'notice-warning' : 'notice-info' );

		line.textContent = queued
			? sprintf( /* translators: %s: number of comments. */ _n( '%s comment is waiting for a reasoning check.', '%s comments are waiting for a reasoning check.', queued, 'betweenarguments' ), queued.toLocaleString() )
			: __( 'No comments are waiting for a reasoning check.', 'betweenarguments' );

		timerLine.textContent = '';
		if ( offline && queued ) {
			timerLine.textContent = __( 'The checks wait until the site is connected to BetweenArguments.', 'betweenarguments' );
		} else if ( state.paused ) {
			timerLine.textContent = ( state.paused.message || __( 'Checks are paused.', 'betweenarguments' ) ) + ( state.paused.until ? ' ' + sprintf( /* translators: %s: date. */ __( 'They continue on %s.', 'betweenarguments' ), new Date( state.paused.until * 1000 ).toLocaleString() ) : '' );
		} else if ( queued && running ) {
			timerLine.textContent = __( 'Checking…', 'betweenarguments' );
		} else if ( queued && waitUntil > Date.now() ) {
			timerLine.textContent = sprintf( /* translators: %s: time such as 0:42. */ __( 'Next check in %s.', 'betweenarguments' ), clock( ( waitUntil - Date.now() ) / 1000 ) );
		} else if ( queued ) {
			timerLine.textContent = __( 'Next check starting…', 'betweenarguments' );
		}

		hint.textContent = '';
		if ( offline && queued && ! state.reconnect ) {
			hint.appendChild( document.createTextNode( __( 'Comment checks run from this server, so they need the site’s own BetweenArguments account or API token: guest checks from a server would share one allowance with every other site on the same host.', 'betweenarguments' ) + ' ' ) );
			if ( config.settingsUrl ) {
				hint.appendChild( link( config.settingsUrl + '#betweenarguments-connection', __( 'Connect the site', 'betweenarguments' ) ) );
			}
		} else if ( state.reconnect ) {
			hint.appendChild( document.createTextNode( __( 'BetweenArguments no longer accepts this site’s connection, so comment checks are stopped until it is reconnected.', 'betweenarguments' ) + ' ' ) );
			if ( config.settingsUrl ) {
				hint.appendChild( link( config.settingsUrl + '#betweenarguments-connection', __( 'Reconnect', 'betweenarguments' ) ) );
			}
		} else if ( queued && state.cooldown > 0 ) {
			hint.appendChild(
				document.createTextNode(
					sprintf( /* translators: 1: plan, 2: seconds. */ _n( 'With this connection (%1$s) there is a %2$s-second wait between checks.', 'With this connection (%1$s) there is a %2$s-second wait between checks.', state.cooldown, 'betweenarguments' ), state.tierLabel, state.cooldown.toLocaleString() ) +
						' ' +
						__( 'An API token removes the wait.', 'betweenarguments' ) +
						' '
				)
			);
			if ( config.settingsUrl ) {
				hint.appendChild( link( config.settingsUrl + '#betweenarguments-connection', __( 'Add a token in the settings', 'betweenarguments' ) ) );
			}
			if ( state.apiUrl && /^https?:\/\//i.test( state.apiUrl ) ) {
				hint.appendChild( document.createTextNode( ' · ' ) );
				hint.appendChild( link( state.apiUrl, __( 'About API access', 'betweenarguments' ), true ) );
			}
		}
		if ( queued && ! offline && state.mode === 'quick' && ! state.reconnect ) {
			if ( hint.childNodes.length ) {
				hint.appendChild( el( 'br' ) );
			}
			hint.appendChild( document.createTextNode( __( 'These checks run without tone ratings, which matter most for moderation, because this connection does not include them.', 'betweenarguments' ) ) );
		}

		actions.textContent = '';
		if ( state.paused && queued ) {
			var resume = el( 'button', { type: 'button', class: 'button' }, __( 'Try again now', 'betweenarguments' ) );
			resume.addEventListener( 'click', function () {
				add( state.ids || [] );
			} );
			actions.appendChild( resume );
			actions.appendChild( document.createTextNode( ' ' ) );
		}
		if ( queued ) {
			var cancel = el( 'button', { type: 'button', class: 'button-link' }, __( 'Cancel the waiting checks', 'betweenarguments' ) );
			cancel.addEventListener( 'click', cancelAll );
			actions.appendChild( cancel );
		}
	}

	function apply( next ) {
		if ( next.cells ) {
			replaceCells( next.cells );
		}
		state = next;
		waitUntil = next.wait > 0 ? Date.now() + next.wait * 1000 : 0;
		render();
		schedule();
	}

	function schedule() {
		window.clearTimeout( timer );
		window.clearInterval( ticker );
		if ( ! state.queued || state.paused || state.connected === false ) {
			return;
		}
		var delay = Math.max( 0, waitUntil - Date.now() );
		if ( delay > 0 ) {
			ticker = window.setInterval( render, 1000 );
		}
		timer = window.setTimeout( run, delay + 300 );
	}

	function fail( error ) {
		running = false;
		var timerLine = box.querySelector( '.betweenarguments-queue__timer' );
		box.hidden = false;
		timerLine.textContent = ( error && error.message ) || __( 'The check could not be started. Try again.', 'betweenarguments' );
		// Try again later; the server keeps the queue.
		timer = window.setTimeout( run, 15000 );
	}

	function run() {
		if ( running ) {
			return;
		}
		running = true;
		render();
		apiFetch( { path: '/betweenarguments/v1/comments/queue/run', method: 'POST', data: { visible: visible() } } )
			.then( function ( next ) {
				running = false;
				apply( next );
			} )
			.catch( fail );
	}

	function add( ids ) {
		apiFetch( { path: '/betweenarguments/v1/comments/queue', method: 'POST', data: { ids: ids, visible: visible() } } )
			.then( function ( next ) {
				apply( next );
				if ( ! next.wait && ! next.paused && next.connected !== false ) {
					run();
				}
			} )
			.catch( fail );
	}

	function cancelAll() {
		apiFetch( { path: '/betweenarguments/v1/comments/queue?' + visible().map( function ( id ) { return 'visible[]=' + id; } ).join( '&' ), method: 'DELETE' } )
			.then( apply )
			.catch( fail );
	}

	document.addEventListener( 'click', function ( event ) {
		var action = event.target.closest ? event.target.closest( '.betweenarguments-row-check' ) : null;
		if ( ! action ) {
			return;
		}
		event.preventDefault();
		var id = parseInt( action.getAttribute( 'data-comment-id' ), 10 );
		if ( id ) {
			add( [ id ] );
		}
	} );

	waitUntil = state.wait > 0 ? Date.now() + state.wait * 1000 : 0;
	render();
	schedule();
} )( window.wp, window.betweenargumentsComments );

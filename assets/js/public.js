/**
 * "Check my reasoning" on the public comment form.
 *
 * Runs only when the visitor presses the button. The visitor's browser sends the comment text to
 * BetweenArguments directly, as a guest (no token, no cookies), and shows the result only here.
 *
 * @package BetweenArguments
 */
( function ( config ) {
	'use strict';

	if ( ! config || ! window.fetch ) {
		return;
	}
	var t = config.strings;
	// The handoff endpoint's own limit (the Premium limit on the site), not the guest check limit.
	var HANDOFF_MAX = 90000;

	function format( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var index = 0;
		return template.replace( /%(\d+\$)?s/g, function ( match, position ) {
			var value = position ? args[ parseInt( position, 10 ) - 1 ] : args[ index++ ];
			return String( value );
		} );
	}

	function num( value ) {
		try {
			return new Intl.NumberFormat( config.locale ).format( value );
		} catch ( e ) {
			return String( value );
		}
	}

	function clock( seconds ) {
		seconds = Math.max( 0, Math.ceil( seconds ) );
		var m = Math.floor( seconds / 60 );
		var s = seconds % 60;
		return m + ':' + ( s < 10 ? '0' : '' ) + s;
	}

	function safeUrl( url ) {
		return typeof url === 'string' && /^https?:\/\//i.test( url ) ? url : null;
	}

	function node( tag, className, text ) {
		var el = document.createElement( tag );
		if ( className ) {
			el.className = className;
		}
		if ( text ) {
			el.textContent = text;
		}
		return el;
	}

	function external( href, text ) {
		var a = node( 'a', null, text );
		a.href = href;
		a.target = '_blank';
		a.rel = 'noopener noreferrer';
		a.appendChild( node( 'span', 'screen-reader-text', ' ' + t.newTab ) );
		return a;
	}

	function normalize( text ) {
		return String( text || '' ).replace( /\r\n?/g, '\n' ).trim();
	}

	function firstPart( text, limit ) {
		var chars = Array.from( text );
		if ( chars.length <= limit ) {
			return text;
		}
		var head = chars.slice( 0, limit ).join( '' );
		var re = /[.!?…]["”’)\]]*(?=\s)|\n/g;
		var match;
		var cut = -1;
		var probe = head + ' ';
		while ( ( match = re.exec( probe ) ) !== null ) {
			cut = match.index + match[ 0 ].length;
		}
		if ( cut >= Math.floor( limit * 0.3 ) ) {
			return head.slice( 0, cut ).trim();
		}
		if ( /\s/.test( chars[ limit ] ) ) {
			return head.trim();
		}
		var space = head.lastIndexOf( ' ' );
		return space > limit * 0.3 ? head.slice( 0, space ).trim() : head;
	}

	function call( path, body ) {
		return window
			.fetch( config.endpoint + path, {
				method: 'POST',
				mode: 'cors',
				credentials: 'omit',
				referrerPolicy: 'no-referrer',
				headers: { 'Content-Type': 'application/json', 'X-BA-Client': config.client },
				body: JSON.stringify( body ),
			} )
			.then( function ( response ) {
				return response.json().then(
					function ( json ) {
						return { status: response.status, body: json || {} };
					},
					function () {
						return { status: response.status, body: {} };
					}
				);
			} );
	}

	function nudge( upgrade ) {
		if ( ! upgrade || ! upgrade.title || ! safeUrl( upgrade.url ) ) {
			return null;
		}
		var box = node( 'p', 'betweenarguments-selfcheck__nudge' );
		box.appendChild( node( 'strong', null, upgrade.title ) );
		if ( upgrade.message ) {
			box.appendChild( document.createTextNode( ' ' + upgrade.message + ' ' ) );
		}
		// The comment form has no connect flow, so "connect" opens the page as the contract says.
		box.appendChild( external( upgrade.url, upgrade.cta || upgrade.title ) );
		return box;
	}

	function showResult( out, data ) {
		var strength = data.strength || {};
		var reasoning = data.reasoning || {};
		var fallacies = Array.isArray( data.fallacies ) ? data.fallacies : [];
		if ( reasoning.heading ) {
			out.appendChild( node( 'p', 'betweenarguments-selfcheck__strength', reasoning.heading ) );
			if ( reasoning.description ) {
				out.appendChild( node( 'p', null, reasoning.description ) );
			}
		} else if ( strength.label ) {
			var p = node( 'p', 'betweenarguments-selfcheck__strength' );
			p.appendChild( document.createTextNode( t.strength + ': ' ) );
			p.appendChild( node( 'strong', null, strength.label ) );
			if ( typeof strength.steps === 'number' ) {
				var steps = node( 'span', 'betweenarguments-selfcheck__steps' );
				steps.setAttribute( 'role', 'img' );
				steps.setAttribute( 'aria-label', format( t.strengthAria, strength.label, strength.steps, strength.max_steps || 5 ) );
				for ( var i = 1; i <= ( strength.max_steps || 5 ); i++ ) {
					steps.appendChild( node( 'span', i <= strength.steps ? 'is-on' : '' ) );
				}
				p.appendChild( steps );
			}
			out.appendChild( p );
		}
		if ( fallacies.length ) {
			out.appendChild( node( 'p', 'betweenarguments-selfcheck__heading', t.fallacies ) );
			var list = node( 'ul' );
			fallacies.forEach( function ( fallacy ) {
				var li = node( 'li' );
				li.appendChild( safeUrl( fallacy.url ) ? external( fallacy.url, fallacy.title ) : node( 'strong', null, fallacy.title ) );
				if ( fallacy.definition ) {
					li.appendChild( document.createTextNode( ': ' + fallacy.definition ) );
				}
				list.appendChild( li );
			} );
			out.appendChild( list );
		} else if ( ! reasoning.heading && typeof strength.steps === 'number' ) {
			out.appendChild( node( 'p', null, t.noFallacies ) );
		}
		var highlights = data.tone && Array.isArray( data.tone.highlights ) ? data.tone.highlights : [];
		if ( highlights.length ) {
			out.appendChild( node( 'p', 'betweenarguments-selfcheck__heading', t.tone ) );
			var tones = node( 'ul' );
			highlights.forEach( function ( item ) {
				tones.appendChild( node( 'li', null, item.title + ': ' + item.label ) );
			} );
			out.appendChild( tones );
		}
		out.appendChild( node( 'p', 'betweenarguments-selfcheck__private', t.private ) );
	}

	function setup( box ) {
		var form = box.closest( 'form' );
		var field = form ? form.querySelector( 'textarea[name="comment"]' ) : null;
		var button = box.querySelector( '.betweenarguments-selfcheck__button' );
		var out = box.querySelector( '.betweenarguments-selfcheck__result' );
		if ( ! field || ! button || ! out ) {
			return;
		}
		var countdown = null;
		box.hidden = false;

		function busy( on ) {
			button.disabled = on;
			button.setAttribute( 'aria-busy', on ? 'true' : 'false' );
		}

		function waitFor( seconds, upgrade ) {
			var until = Date.now() + seconds * 1000;
			var line = node( 'p', 'betweenarguments-selfcheck__wait' );
			out.appendChild( line );
			var extra = nudge( upgrade );
			if ( extra ) {
				out.appendChild( extra );
			}
			button.disabled = true;
			window.clearInterval( countdown );
			function tick() {
				var left = ( until - Date.now() ) / 1000;
				if ( left <= 0 ) {
					window.clearInterval( countdown );
					line.textContent = '';
					button.disabled = false;
					return;
				}
				line.textContent = format( t.wait, clock( left ) );
			}
			tick();
			countdown = window.setInterval( tick, 1000 );
		}

		// The handoff link opens once per browser session, so it is opened in a new tab at once and
		// never kept. The tab is opened inside the click so pop-up blockers allow it.
		function handoff( text ) {
			var link = node( 'button', 'betweenarguments-selfcheck__link', t.handoff );
			link.type = 'button';
			link.addEventListener( 'click', function () {
				var tab = window.open( '', '_blank' );
				link.disabled = true;
				call( '/handoff', { text: firstPart( text, HANDOFF_MAX ), mode: 'quick' } )
					.then( function ( res ) {
						var url = res.body && safeUrl( res.body.url );
						if ( url && tab ) {
							tab.opener = null;
							tab.location.href = url;
							link.replaceWith( node( 'span', null, t.handoffOpened ) );
						} else if ( url ) {
							link.replaceWith( external( url, t.handoffReady ) );
						} else {
							if ( tab ) {
								tab.close();
							}
							link.replaceWith( node( 'span', null, ( res.body && res.body.message ) || t.failed ) );
						}
					} )
					.catch( function () {
						if ( tab ) {
							tab.close();
						}
						link.replaceWith( node( 'span', null, t.failed ) );
					} );
			} );
			return link;
		}

		function check( text ) {
			out.textContent = '';
			if ( ! text ) {
				out.appendChild( node( 'p', null, t.empty ) );
				field.focus();
				return;
			}
			busy( true );
			out.appendChild( node( 'p', null, t.checking ) );
			call( '/check', { text: text, mode: 'quick' } )
				.then( function ( res ) {
					busy( false );
					out.textContent = '';
					var body = res.body || {};
					if ( res.status === 200 && body.data ) {
						showResult( out, body.data );
						if ( body.account && body.account.retry_after > 0 ) {
							waitFor( body.account.retry_after, null );
						}
						return;
					}
					out.appendChild( node( 'p', null, body.message || t.failed ) );
					if ( body.code === 'text_too_long' && body.limit ) {
						out.appendChild( node( 'p', null, format( t.tooLong, num( body.length ), num( body.limit ) ) ) );
						var part = firstPart( text, body.limit );
						var actions = node( 'p', 'betweenarguments-selfcheck__actions' );
						var shorter = node( 'button', 'betweenarguments-selfcheck__link', format( t.firstPart, num( Array.from( part ).length ) ) );
						shorter.type = 'button';
						shorter.addEventListener( 'click', function () {
							check( part );
						} );
						actions.appendChild( shorter );
						actions.appendChild( document.createTextNode( ' ' ) );
						actions.appendChild( handoff( text ) );
						out.appendChild( actions );
						var n = nudge( body.upgrade );
						if ( n ) {
							out.appendChild( n );
						}
					} else if ( ( body.code === 'cooldown' || body.code === 'rate_limited' || body.code === 'analysis_in_progress' ) && typeof body.retry_after === 'number' ) {
						waitFor( body.retry_after, body.upgrade );
					} else if ( [ 'text_required', 'invalid_request', 'invalid_mode', 'plan_required', 'cooldown', 'rate_limited', 'analysis_in_progress' ].indexOf( body.code ) === -1 ) {
						// analysis_unavailable, server_error and any code this version does not know: offer to try again.
						var again = node( 'button', 'betweenarguments-selfcheck__link', t.retry );
						again.type = 'button';
						again.addEventListener( 'click', function () {
							check( text );
						} );
						out.appendChild( again );
					}
				} )
				.catch( function () {
					busy( false );
					out.textContent = '';
					out.appendChild( node( 'p', null, t.failed ) );
				} );
		}

		button.addEventListener( 'click', function () {
			check( normalize( field.value ) );
		} );
	}

	function init() {
		Array.prototype.forEach.call( document.querySelectorAll( '.betweenarguments-selfcheck' ), setup );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )( window.betweenargumentsPublic );

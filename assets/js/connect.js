/**
 * Settings and profile pages: the device connect flow, disconnecting, pasting a token, and the
 * dismissible "reconnect" notice. Every call goes to the plugin's REST routes; the server talks
 * to BetweenArguments and keeps the token.
 *
 * @package BetweenArguments
 */
( function ( wp ) {
	'use strict';

	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var apiFetch = wp.apiFetch;

	function clock( seconds ) {
		seconds = Math.max( 0, Math.ceil( seconds ) );
		var m = Math.floor( seconds / 60 );
		var s = seconds % 60;
		return m + ':' + ( s < 10 ? '0' : '' ) + s;
	}

	function message( box, text, kind ) {
		var flow = box.querySelector( '.betweenarguments-connect__flow' );
		flow.hidden = false;
		flow.textContent = '';
		var p = document.createElement( 'div' );
		p.className = 'notice inline notice-' + ( kind || 'info' );
		var inner = document.createElement( 'p' );
		inner.textContent = text;
		p.appendChild( inner );
		flow.appendChild( p );
		return flow;
	}

	function busy( box, on ) {
		box.querySelectorAll( 'button' ).forEach( function ( button ) {
			button.disabled = on;
		} );
	}

	function fail( box, error ) {
		busy( box, false );
		message( box, ( error && error.message ) || __( 'Something went wrong. Try again.', 'betweenarguments' ), 'error' );
	}

	function startConnect( box ) {
		var scope = box.getAttribute( 'data-scope' );
		// Open the tab now, inside the click, so pop-up blockers allow it; it is pointed at the approval page below.
		var tab = window.open( '', '_blank' );
		busy( box, true );
		apiFetch( { path: '/betweenarguments/v1/connect', method: 'POST', data: { scope: scope } } )
			.then( function ( response ) {
				if ( ! response.ok ) {
					if ( tab ) {
						tab.close();
					}
					fail( box, response.error );
					return;
				}
				if ( tab ) {
					tab.opener = null;
					tab.location.href = response.verification_url;
				}
				showWaiting( box, scope, response, ! tab );
			} )
			.catch( function ( error ) {
				if ( tab ) {
					tab.close();
				}
				fail( box, error );
			} );
	}

	function showWaiting( box, scope, response, blocked ) {
		var flow = box.querySelector( '.betweenarguments-connect__flow' );
		var deadline = Date.now() + response.expires_in * 1000;
		var interval = Math.max( 1, response.interval || 3 );
		var stopped = false;

		flow.hidden = false;
		flow.textContent = '';
		var wrap = document.createElement( 'div' );
		wrap.className = 'betweenarguments-flow';

		var intro = document.createElement( 'p' );
		intro.textContent = blocked
			? __( 'Open the approval page, sign in or create an account, and approve this site.', 'betweenarguments' )
			: __( 'Approve the connection in the new tab. Sign in or create an account there if you need to.', 'betweenarguments' );
		wrap.appendChild( intro );

		var code = document.createElement( 'p' );
		code.appendChild( document.createTextNode( __( 'The page should show this code:', 'betweenarguments' ) + ' ' ) );
		var strong = document.createElement( 'code' );
		strong.className = 'betweenarguments-code';
		strong.textContent = response.user_code;
		code.appendChild( strong );
		wrap.appendChild( code );

		var link = document.createElement( 'a' );
		link.href = response.verification_url;
		link.target = '_blank';
		link.rel = 'noopener noreferrer';
		link.className = 'button' + ( blocked ? ' button-primary' : '' );
		link.textContent = __( 'Open the approval page', 'betweenarguments' );
		var sr = document.createElement( 'span' );
		sr.className = 'screen-reader-text';
		sr.textContent = ' ' + __( '(opens in a new tab)', 'betweenarguments' );
		link.appendChild( sr );
		wrap.appendChild( link );

		var cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = 'button-link betweenarguments-cancel';
		cancel.textContent = __( 'Cancel', 'betweenarguments' );
		cancel.addEventListener( 'click', function () {
			stopped = true;
			busy( box, false );
			flow.hidden = true;
			flow.textContent = '';
		} );
		wrap.appendChild( document.createTextNode( ' ' ) );
		wrap.appendChild( cancel );

		var waiting = document.createElement( 'p' );
		waiting.className = 'description';
		waiting.setAttribute( 'role', 'status' );
		wrap.appendChild( waiting );
		flow.appendChild( wrap );
		cancel.disabled = false;

		function tick() {
			if ( stopped ) {
				return;
			}
			var left = ( deadline - Date.now() ) / 1000;
			if ( left <= 0 ) {
				busy( box, false );
				message( box, __( 'The connection request expired. Start again.', 'betweenarguments' ), 'warning' );
				return;
			}
			waiting.textContent = sprintf( /* translators: %s: time left such as 9:42. */ __( 'Waiting for approval… The request expires in %s.', 'betweenarguments' ), clock( left ) );
		}
		var ticker = window.setInterval( function () {
			if ( stopped ) {
				window.clearInterval( ticker );
				return;
			}
			tick();
		}, 1000 );
		tick();

		function poll() {
			if ( stopped || Date.now() > deadline ) {
				window.clearInterval( ticker );
				return;
			}
			apiFetch( { path: '/betweenarguments/v1/connect/poll', method: 'POST', data: { scope: scope } } )
				.then( function ( result ) {
					if ( stopped ) {
						return;
					}
					if ( result.status === 'approved' ) {
						stopped = true;
						window.clearInterval( ticker );
						message( box, __( 'Connected. Reloading…', 'betweenarguments' ), 'success' );
						window.location.reload();
						return;
					}
					if ( result.status === 'pending' ) {
						interval = Math.max( 1, result.interval || interval );
						window.setTimeout( poll, interval * 1000 );
						return;
					}
					stopped = true;
					window.clearInterval( ticker );
					busy( box, false );
					message( box, result.message || __( 'The connection was not completed.', 'betweenarguments' ), result.status === 'denied' ? 'warning' : 'error' );
				} )
				.catch( function () {
					window.setTimeout( poll, interval * 2000 );
				} );
		}
		window.setTimeout( poll, interval * 1000 );
	}

	function disconnect( box ) {
		busy( box, true );
		apiFetch( { path: '/betweenarguments/v1/token?scope=' + encodeURIComponent( box.getAttribute( 'data-scope' ) ), method: 'DELETE' } )
			.then( function ( result ) {
				message( box, result.message + ' ' + __( 'Reloading…', 'betweenarguments' ), 'success' );
				window.setTimeout( function () {
					window.location.reload();
				}, 1200 );
			} )
			.catch( function ( error ) {
				fail( box, error );
			} );
	}

	function saveToken( box ) {
		var input = box.querySelector( '.betweenarguments-token' );
		var token = ( input.value || '' ).trim();
		if ( ! token ) {
			input.focus();
			return;
		}
		busy( box, true );
		apiFetch( { path: '/betweenarguments/v1/token', method: 'POST', data: { scope: box.getAttribute( 'data-scope' ), token: token } } )
			.then( function ( result ) {
				input.value = '';
				if ( ! result.ok ) {
					busy( box, false );
					message( box, result.message, 'error' );
					return;
				}
				message( box, result.message + ' ' + __( 'Reloading…', 'betweenarguments' ), 'success' );
				window.location.reload();
			} )
			.catch( function ( error ) {
				input.value = '';
				fail( box, error );
			} );
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		var box = target.closest ? target.closest( '.betweenarguments-connect' ) : null;
		if ( box && target.closest( '.betweenarguments-connect-start' ) ) {
			startConnect( box );
		} else if ( box && target.closest( '.betweenarguments-disconnect' ) ) {
			disconnect( box );
		} else if ( box && target.closest( '.betweenarguments-token-save' ) ) {
			saveToken( box );
		} else if ( target.classList && target.classList.contains( 'notice-dismiss' ) ) {
			var notice = target.closest( '.betweenarguments-reconnect-notice' );
			if ( notice ) {
				apiFetch( { path: '/betweenarguments/v1/reconnect/dismiss', method: 'POST', data: { scope: notice.getAttribute( 'data-scope' ) } } ).catch( function () {} );
			}
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Enter' && event.target.classList && event.target.classList.contains( 'betweenarguments-token' ) ) {
			event.preventDefault();
			saveToken( event.target.closest( '.betweenarguments-connect' ) );
		}
	} );

	// The "hold rude comments" option only applies with the automatic check.
	var auto = document.getElementById( 'betweenarguments-auto-check-comments' );
	var hold = document.getElementById( 'betweenarguments-hold-rude-comments' );
	if ( auto && hold ) {
		auto.addEventListener( 'change', function () {
			hold.disabled = ! auto.checked;
			if ( ! auto.checked ) {
				hold.checked = false;
			}
		} );
	}
} )( window.wp );

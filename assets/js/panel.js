/**
 * BetweenArguments "Check reasoning" panel, shared by the block editor and the classic editor.
 *
 * Plain JavaScript against the wp.* globals, without a build step. It talks only to the plugin's
 * own REST routes (wp.apiFetch adds the REST nonce); the site's server calls BetweenArguments.
 *
 * @package BetweenArguments
 */
( function ( wp, config ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var Button = wp.components.Button;
	var Notice = wp.components.Notice;
	var Spinner = wp.components.Spinner;
	var apiFetch = wp.apiFetch;

	config = config || {};
	var locale = config.locale || document.documentElement.lang || undefined;
	var MODES = [ 'quick', 'tone', 'deep' ];
	// The handoff endpoint's own limit (the Premium limit on the site), whatever the account's check limit.
	var HANDOFF_MAX = 90000;
	// A review written in the background (Premium) is collected for ten minutes, as the contract says.
	var REVIEW_MAX_AGE = 600;

	/* ---------- Text helpers (mirror BetweenArguments_Text in PHP) ---------- */

	var BLOCK_TAGS = /^(P|DIV|H[1-6]|LI|BLOCKQUOTE|PRE|TR|SECTION|ARTICLE|HEADER|FOOTER|UL|OL|TABLE|DD|DT|FIGCAPTION)$/;
	var SKIP_TAGS = /^(SCRIPT|STYLE|FIGURE|SVG|IFRAME|NOSCRIPT|TEMPLATE)$/;

	function normalize( text ) {
		return String( text || '' )
			.replace( /\r\n?/g, '\n' )
			// eslint-disable-next-line no-control-regex
			.replace( /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, '' )
			.trim();
	}

	/**
	 * Readable text from post HTML: block comments and markup removed, paragraphs kept.
	 *
	 * @param {string} html HTML.
	 * @return {string} Text.
	 */
	function htmlToText( html ) {
		if ( ! html ) {
			return '';
		}
		var doc = new window.DOMParser().parseFromString( '<body>' + html + '</body>', 'text/html' );
		var out = [];
		( function walk( node ) {
			for ( var child = node.firstChild; child; child = child.nextSibling ) {
				if ( child.nodeType === 3 ) {
					out.push( child.nodeValue );
				} else if ( child.nodeType === 1 ) {
					if ( SKIP_TAGS.test( child.nodeName ) ) {
						continue;
					}
					if ( child.nodeName === 'BR' ) {
						out.push( '\n' );
						continue;
					}
					walk( child );
					if ( BLOCK_TAGS.test( child.nodeName ) ) {
						out.push( '\n\n' );
					}
				}
			}
		} )( doc.body );
		return normalize(
			out
				.join( '' )
				.replace( / /g, ' ' )
				// Shortcodes with attributes, such as [gallery ids="1,2"], and their closing tags; "[sic]" stays.
				.replace( /\[[a-z][\w-]*\s[^\]]*=[^\]]*\]|\[\/[a-z][\w-]*\]/gi, '' )
				.replace( /[ \t]+/g, ' ' )
				.replace( / *\n */g, '\n' )
				.replace( /\n{3,}/g, '\n\n' )
		);
	}

	function count( text ) {
		return Array.from( text ).length;
	}

	/**
	 * First part of a text, cut after the last full sentence within the limit.
	 *
	 * @param {string} text  Text.
	 * @param {number} limit Characters.
	 * @return {string} Shortened text.
	 */
	function firstPart( text, limit ) {
		var chars = Array.from( text );
		if ( chars.length <= limit ) {
			return text;
		}
		var head = chars.slice( 0, limit ).join( '' );
		var min = Math.floor( limit * 0.3 );
		var re = /[.!?…]["”’)\]]*(?=\s)|\n/g;
		var match;
		var cut = -1;
		var probe = head + ' ';
		while ( ( match = re.exec( probe ) ) !== null ) {
			cut = match.index + match[ 0 ].length;
		}
		if ( cut >= 0 && count( head.slice( 0, cut ) ) >= min ) {
			return head.slice( 0, cut ).replace( /\s+$/, '' );
		}
		if ( /\s/.test( chars[ limit ] ) ) {
			return head.replace( /\s+$/, '' );
		}
		var space = head.lastIndexOf( ' ' );
		if ( space > 0 && count( head.slice( 0, space ) ) >= min ) {
			return head.slice( 0, space ).replace( /\s+$/, '' );
		}
		return head;
	}

	/**
	 * FNV-1a over UTF-8 bytes, the same as BetweenArguments_Text::fingerprint().
	 *
	 * @param {string} text Text.
	 * @return {string} Eight hex characters.
	 */
	function fingerprint( text ) {
		var bytes = window.TextEncoder ? new window.TextEncoder().encode( text ) : unescape( encodeURIComponent( text ) ).split( '' ).map( function ( c ) {
			return c.charCodeAt( 0 );
		} );
		var hash = 0x811c9dc5;
		for ( var i = 0; i < bytes.length; i++ ) {
			hash ^= bytes[ i ];
			hash = Math.imul( hash, 0x01000193 ) >>> 0;
		}
		return ( '0000000' + hash.toString( 16 ) ).slice( -8 );
	}

	function num( value ) {
		try {
			return new Intl.NumberFormat( locale ).format( value );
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

	function when( timestamp ) {
		try {
			return new Date( timestamp * 1000 ).toLocaleString( locale, { dateStyle: 'medium', timeStyle: 'short' } );
		} catch ( e ) {
			return new Date( timestamp * 1000 ).toLocaleString();
		}
	}

	function safeUrl( url ) {
		return typeof url === 'string' && /^https?:\/\//i.test( url ) ? url : null;
	}

	function modeLabel( mode ) {
		if ( mode === 'tone' ) {
			return __( 'Quick check with tone', 'betweenarguments' );
		}
		if ( mode === 'deep' ) {
			return __( 'Deep review', 'betweenarguments' );
		}
		return __( 'Quick check', 'betweenarguments' );
	}

	/**
	 * Name of a tier, from the server's plan list (never a name of our own); the translated names are
	 * only for when the list is missing.
	 *
	 * @param {string} tier   Tier.
	 * @param {Object} status Status with plans.
	 * @return {string} Name.
	 */
	function tierLabel( tier, status ) {
		if ( tier === 'guest' ) {
			return __( 'guest', 'betweenarguments' );
		}
		var plans = ( status && Array.isArray( status.plans ) ) ? status.plans : [];
		for ( var i = 0; i < plans.length; i++ ) {
			if ( plans[ i ] && plans[ i ].tier === tier && plans[ i ].name ) {
				return String( plans[ i ].name );
			}
		}
		switch ( tier ) {
			case 'member':
				return __( 'Free account', 'betweenarguments' );
			case 'api':
				return __( 'API access', 'betweenarguments' );
		}
		tier = String( tier || '' );
		return tier.charAt( 0 ).toUpperCase() + tier.slice( 1 );
	}

	/* ---------- A tiny shared store, so the sidebar and the pre-publish panel show the same state ---------- */

	var state = {
		status: null,
		statusError: null,
		mode: 'quick',
		target: 'post',
		running: null,
		outcome: null,
		handoff: null,
		waitUntil: 0,
		dismissedNudge: false,
	};
	var listeners = [];

	function setState( patch ) {
		state = Object.assign( {}, state, typeof patch === 'function' ? patch( state ) : patch );
		listeners.slice().forEach( function ( listener ) {
			listener( state );
		} );
	}

	function useStore() {
		var pair = useState( state );
		useEffect( function () {
			var listener = function ( next ) {
				pair[ 1 ]( next );
			};
			listeners.push( listener );
			listener( state );
			return function () {
				listeners = listeners.filter( function ( l ) {
					return l !== listener;
				} );
			};
		}, [] );
		return pair[ 0 ];
	}

	function useNow( active ) {
		var pair = useState( Date.now() );
		useEffect(
			function () {
				if ( ! active ) {
					return undefined;
				}
				var timer = window.setInterval( function () {
					pair[ 1 ]( Date.now() );
				}, 1000 );
				return function () {
					window.clearInterval( timer );
				};
			},
			[ active ]
		);
		return pair[ 0 ];
	}

	function setWaitFrom( account, retryAfter ) {
		var seconds = typeof retryAfter === 'number' ? retryAfter : account && typeof account.retry_after === 'number' ? account.retry_after : null;
		if ( seconds !== null ) {
			setState( { waitUntil: seconds > 0 ? Date.now() + seconds * 1000 : 0 } );
		}
	}

	/**
	 * Calls BetweenArguments from this browser, as a guest. Used only when neither the author nor the
	 * site is connected: guest checks from the site's server would share one allowance with every other
	 * site on the same host, while the author's own browser is counted per the author's network.
	 *
	 * @param {string}      method Method.
	 * @param {string}      path   Path below /api/plugin/v1.
	 * @param {Object|null} body   JSON body.
	 * @return {Promise<Object>} { status, body }.
	 */
	function direct( method, path, body ) {
		var headers = { 'X-BA-Client': config.client };
		if ( body ) {
			headers[ 'Content-Type' ] = 'application/json';
		}
		return window
			.fetch( config.browserApi + path, {
				method: method,
				mode: 'cors',
				credentials: 'omit',
				referrerPolicy: 'no-referrer',
				headers: headers,
				body: body ? JSON.stringify( body ) : undefined,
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

	function errorBody( body, status ) {
		body = body || {};
		if ( ! body.code ) {
			body = Object.assign( {}, body, { code: 'server_error', message: body.message || sprintf( /* translators: %d: HTTP status. */ __( 'BetweenArguments answered with an error (HTTP %d). Try again in a moment.', 'betweenarguments' ), status ) } );
		}
		return body;
	}

	function loadDirectStatus( status ) {
		return direct( 'GET', '/me' )
			.then( function ( res ) {
				if ( res.status !== 200 || ! res.body.account ) {
					setState( { status: status, statusError: errorBody( res.body, res.status ).message } );
					return;
				}
				var merged = Object.assign( {}, status, {
					direct: true,
					account: res.body.account,
					upgrade: res.body.upgrade,
					plans: res.body.plans || [],
					urls: res.body.urls || {},
				} );
				setState( { status: merged, statusError: null } );
				setWaitFrom( res.body.account );
			} )
			.catch( function () {
				setState( { status: status, statusError: __( 'Could not reach BetweenArguments from this browser. Check the connection and try again.', 'betweenarguments' ) } );
			} );
	}

	var statusRequest = null;

	function loadStatus( refresh ) {
		if ( statusRequest && ! refresh ) {
			return statusRequest;
		}
		statusRequest = apiFetch( {
			path: '/betweenarguments/v1/status?post_id=' + ( config.postId || 0 ) + ( refresh ? '&refresh=1' : '' ),
		} )
			.then( function ( status ) {
				if ( status.scope === 'guest' ) {
					return loadDirectStatus( status );
				}
				setState( { status: status, statusError: null } );
				setWaitFrom( status.account );
				resumePending( status.pending );
				return status;
			} )
			.catch( function ( error ) {
				setState( { statusError: ( error && error.message ) || __( 'Could not load the check settings.', 'betweenarguments' ) } );
			} );
		return statusRequest;
	}

	/* ---------- Checks ---------- */

	function applyOutcome( outcome, sent ) {
		var patch = { running: null, outcome: Object.assign( { sent: sent, at: Date.now() / 1000 }, outcome ) };
		if ( outcome.account && state.status ) {
			patch.status = Object.assign( {}, state.status, {
				account: outcome.account,
				upgrade: outcome.upgrade !== undefined ? outcome.upgrade : state.status.upgrade,
			} );
		}
		if ( outcome.saved && patch.status ) {
			patch.status.saved = outcome.saved;
		} else if ( outcome.saved && state.status ) {
			patch.status = Object.assign( {}, state.status, { saved: outcome.saved } );
		}
		setState( patch );
		var error = outcome.error || {};
		setWaitFrom( outcome.account, typeof error.retry_after === 'number' ? error.retry_after : undefined );
		if ( outcome.reconnect ) {
			loadStatus( true );
		}
		if ( error.code === 'analysis_in_progress' && typeof error.retry_after === 'number' ) {
			window.setTimeout( function () {
				runCheck( sent );
			}, Math.max( 2, error.retry_after ) * 1000 );
		}
	}

	function failure( error ) {
		return {
			ok: false,
			error: {
				code: ( error && error.code ) || 'request_failed',
				message: ( error && error.message ) || __( 'The check could not be started. Try again.', 'betweenarguments' ),
			},
		};
	}

	/**
	 * Seconds until the next poll of a job: a review written in the background says how long to wait.
	 *
	 * @param {Object|null} review Review progress.
	 * @return {number} Seconds.
	 */
	function pollDelay( review ) {
		return review && typeof review.retry_after === 'number' ? Math.min( 30, Math.max( 2, review.retry_after ) ) : 3;
	}

	function pollJob( id, sent, started ) {
		var elapsed = ( Date.now() - started ) / 1000;
		apiFetch( { path: '/betweenarguments/v1/jobs/' + id + ( elapsed > 10 ? '?run=1' : '' ) } )
			.then( function ( job ) {
				if ( job.state === 'done' ) {
					applyOutcome( job, sent );
					return;
				}
				if ( job.review && state.running && state.running.job === id ) {
					setState( { running: Object.assign( {}, state.running, { review: job.review } ) } );
				}
				window.setTimeout( function () {
					pollJob( id, sent, started );
				}, pollDelay( job.review ) * 1000 );
			} )
			.catch( function ( error ) {
				// A proxy may cut a long request while the review keeps running on the server.
				if ( error && error.code === 'betweenarguments_no_job' ) {
					applyOutcome( failure( error ), sent );
					return;
				}
				var review = state.running && state.running.review;
				if ( ( Date.now() - started ) / 1000 > ( review ? REVIEW_MAX_AGE + 20 : 320 ) ) {
					applyOutcome( failure( error ), sent );
					return;
				}
				window.setTimeout( function () {
					pollJob( id, sent, started );
				}, 5000 );
			} );
	}

	/**
	 * Picks up a check that was still running when the editor was closed or reloaded: the server keeps
	 * the job, and with it the ID of a review written in the background.
	 *
	 * @param {Object|null} pending { job, state, mode, scope, length, elapsed, review }.
	 */
	function resumePending( pending ) {
		if ( ! pending || ! pending.job || state.running || state.outcome ) {
			return;
		}
		var started = Date.now() - ( pending.elapsed || 0 ) * 1000;
		var sent = { text: '', mode: pending.mode || 'deep', scope: pending.scope || 'post', length: pending.length || 0 };
		setState( { running: { mode: sent.mode, started: started, job: pending.job, review: pending.review || null } } );
		pollJob( pending.job, sent, started );
	}

	/**
	 * Runs a check.
	 *
	 * @param {Object} sent { text, scope, mode }.
	 */
	function runDirect( sent ) {
		direct( 'POST', '/check', { text: sent.text, mode: sent.mode } )
			.then( function ( res ) {
				var body = res.body || {};
				if ( res.status === 200 && body.data ) {
					var outcome = { ok: true, result: body.data, cached: !! body.cached, account: body.account, upgrade: body.upgrade };
					if ( config.remember && config.postId && ( sent.scope === 'post' || sent.scope === 'first_part' ) ) {
						apiFetch( { path: '/betweenarguments/v1/saved', method: 'POST', data: { post_id: config.postId, text: sent.text, mode: sent.mode, scope: sent.scope, result: body.data } } )
							.then( function ( saved ) {
								applyOutcome( Object.assign( outcome, { saved: saved.saved } ), sent );
							} )
							.catch( function () {
								applyOutcome( outcome, sent );
							} );
						return;
					}
					applyOutcome( outcome, sent );
					return;
				}
				var error = errorBody( body, res.status );
				applyOutcome( { ok: false, error: error, account: error.account, upgrade: error.upgrade !== undefined ? error.upgrade : undefined }, sent );
			} )
			.catch( function () {
				applyOutcome( failure( { code: 'network_error', message: __( 'Could not reach BetweenArguments from this browser. Try again in a moment.', 'betweenarguments' ) } ), sent );
			} );
	}

	function runCheck( sent ) {
		var started = Date.now();
		setState( { running: { mode: sent.mode, started: started }, outcome: null, handoff: null } );
		if ( state.status && state.status.direct ) {
			runDirect( sent );
			return;
		}
		apiFetch( {
			path: '/betweenarguments/v1/check',
			method: 'POST',
			data: { text: sent.text, mode: sent.mode, post_id: config.postId || 0, scope: sent.scope },
		} )
			.then( function ( outcome ) {
				if ( outcome.ok && outcome.job ) {
					setState( { running: { mode: sent.mode, started: started, job: outcome.job, review: outcome.review || null } } );
					window.setTimeout( function () {
						pollJob( outcome.job, sent, started );
					}, pollDelay( outcome.review ) * 1000 );
					return;
				}
				applyOutcome( outcome, sent );
			} )
			.catch( function ( error ) {
				applyOutcome( failure( error ), sent );
			} );
	}

	/**
	 * "Continue on BetweenArguments": the browser asks for a handoff link and opens it in a new tab at
	 * once. The link opens only once per browser session, so it is never stored or shown for later.
	 * Needs no token, so it always goes from this browser.
	 *
	 * @param {string} text Text.
	 * @param {string} mode Mode to preselect.
	 */
	function startHandoff( text, mode ) {
		// Open the tab inside the click, so pop-up blockers allow it; it is pointed at the link below.
		var tab = window.open( '', '_blank' );
		var sent = firstPart( text, HANDOFF_MAX );
		setState( { handoff: { loading: true } } );
		direct( 'POST', '/handoff', { text: sent, mode: mode } )
			.then( function ( res ) {
				var url = res.body && safeUrl( res.body.url );
				if ( res.status !== 200 || ! url ) {
					if ( tab ) {
						tab.close();
					}
					setState( { handoff: { error: errorBody( res.body, res.status ) } } );
					return;
				}
				var shortened = count( sent ) < count( text );
				if ( tab ) {
					tab.opener = null;
					tab.location.href = url;
					setState( { handoff: { opened: true, shortened: shortened } } );
				} else {
					setState( { handoff: { url: url, shortened: shortened } } );
				}
			} )
			.catch( function () {
				if ( tab ) {
					tab.close();
				}
				setState( { handoff: { error: { message: __( 'Could not reach BetweenArguments from this browser. Try again in a moment.', 'betweenarguments' ) } } } );
			} );
	}

	/* ---------- Pieces of the interface ---------- */

	function ExternalA( props ) {
		var url = safeUrl( props.href );
		if ( ! url ) {
			return null;
		}
		return el(
			'a',
			{ href: url, target: '_blank', rel: 'noopener noreferrer', className: props.className },
			props.children,
			el( 'span', { className: 'screen-reader-text' }, ' ' + __( '(opens in a new tab)', 'betweenarguments' ) ),
			el( 'span', { 'aria-hidden': 'true' }, ' ↗' )
		);
	}

	/**
	 * Where "connect" leads inside WordPress: the settings page for administrators, else the profile.
	 *
	 * @param {Object} status Status.
	 * @return {string|null} URL.
	 */
	function connectUrl( status ) {
		if ( status && status.site && status.site.canManage ) {
			return status.site.url + '#betweenarguments-connection';
		}
		if ( status && status.personal && status.personal.allowed ) {
			return status.personal.url;
		}
		return null;
	}

	/**
	 * The server's nudge. Never our own sales copy.
	 *
	 * @param {Object} props { upgrade, status, dismissible }.
	 */
	function Nudge( props ) {
		var upgrade = props.upgrade;
		if ( ! upgrade || ! upgrade.title ) {
			return null;
		}
		var inside = upgrade.action === 'connect' ? connectUrl( props.status ) : null;
		var href = inside || safeUrl( upgrade.url );
		return el(
			'div',
			{ className: 'betweenarguments-nudge' },
			el( 'p', { className: 'betweenarguments-nudge__title' }, upgrade.title ),
			upgrade.message ? el( 'p', null, upgrade.message ) : null,
			el(
				'p',
				{ className: 'betweenarguments-nudge__actions' },
				href && inside ? el( 'a', { href: href, className: 'components-button is-secondary is-compact' }, upgrade.cta || upgrade.title ) : null,
				href && ! inside ? el( ExternalA, { href: href, className: 'components-button is-secondary is-compact' }, upgrade.cta || upgrade.title ) : null,
				props.dismissible
					? el(
							Button,
							{
								variant: 'tertiary',
								size: 'small',
								onClick: function () {
									setState( { dismissedNudge: true } );
								},
							},
							__( 'Not now', 'betweenarguments' )
					  )
					: null
			)
		);
	}

	function Steps( props ) {
		var steps = props.steps;
		var max = props.max || 5;
		var items = [];
		for ( var i = 1; i <= max; i++ ) {
			items.push( el( 'span', { key: i, className: 'betweenarguments-steps__step' + ( i <= steps ? ' is-on' : '' ) } ) );
		}
		return el( 'span', { className: 'betweenarguments-steps betweenarguments-steps--' + steps, 'aria-hidden': 'true' }, items );
	}

	/**
	 * A check result, shown thinly: strength, explanation, fallacies, tone, deep summary, report link.
	 *
	 * @param {Object} props { result }.
	 */
	function Result( props ) {
		var data = props.result || {};
		var strength = data.strength || {};
		var reasoning = data.reasoning || {};
		var fallacies = Array.isArray( data.fallacies ) ? data.fallacies : [];
		var tone = data.tone;
		var deep = data.deep;
		var parts = [];

		if ( data.title ) {
			parts.push( el( 'p', { key: 'title', className: 'betweenarguments-result__title' }, data.title ) );
		}
		if ( reasoning.heading ) {
			parts.push(
				el(
					'div',
					{ key: 'none', className: 'betweenarguments-result__none' },
					el( 'p', null, el( 'strong', null, reasoning.heading ) ),
					reasoning.description ? el( 'p', null, reasoning.description ) : null
				)
			);
		} else if ( strength.label ) {
			var rated = typeof strength.steps === 'number';
			parts.push(
				el(
					'div',
					{ key: 'strength', className: 'betweenarguments-result__strength' },
					el(
						'p',
						{
							'aria-label': rated
								? sprintf( /* translators: 1: strength label, 2: steps, 3: maximum steps. */ __( 'Strength: %1$s, %2$d of %3$d', 'betweenarguments' ), strength.label, strength.steps, strength.max_steps || 5 )
								: undefined,
						},
						el( 'span', { className: 'betweenarguments-result__label' }, __( 'Strength', 'betweenarguments' ) ),
						' ',
						el( 'strong', null, strength.label ),
						rated ? el( Steps, { steps: strength.steps, max: strength.max_steps } ) : null
					),
					strength.description ? el( 'p', { className: 'betweenarguments-muted' }, strength.description ) : null
				)
			);
		}

		if ( deep && deep.bottom_line ) {
			parts.push( el( 'p', { key: 'bottom' }, el( 'strong', null, __( 'Bottom line:', 'betweenarguments' ) ), ' ', deep.bottom_line ) );
		}
		if ( deep && deep.main_claim ) {
			parts.push( el( 'p', { key: 'claim' }, el( 'strong', null, __( 'Main claim:', 'betweenarguments' ) ), ' ', deep.main_claim ) );
		}

		if ( fallacies.length ) {
			parts.push( el( 'h3', { key: 'fh', className: 'betweenarguments-result__heading' }, __( 'Likely fallacies', 'betweenarguments' ) ) );
			parts.push(
				el(
					'ul',
					{ key: 'fl', className: 'betweenarguments-result__list' },
					fallacies.map( function ( fallacy, index ) {
						return el(
							'li',
							{ key: index },
							safeUrl( fallacy.url ) ? el( ExternalA, { href: fallacy.url }, fallacy.title ) : el( 'strong', null, fallacy.title ),
							fallacy.severity ? el( 'span', { className: 'betweenarguments-tag' }, fallacy.severity ) : null,
							fallacy.definition ? el( 'span', { className: 'betweenarguments-muted betweenarguments-block' }, fallacy.definition ) : null,
							fallacy.explanation ? el( 'span', { className: 'betweenarguments-block' }, fallacy.explanation ) : null,
							fallacy.fix ? el( 'span', { className: 'betweenarguments-block' }, el( 'em', null, __( 'Fix:', 'betweenarguments' ) ), ' ', fallacy.fix ) : null
						);
					} )
				)
			);
		} else if ( ! reasoning.heading && typeof strength.steps === 'number' ) {
			parts.push( el( 'p', { key: 'nofallacy' }, __( 'No likely fallacies found.', 'betweenarguments' ) ) );
		}

		if ( tone && Array.isArray( tone.highlights ) ) {
			parts.push( el( 'h3', { key: 'th', className: 'betweenarguments-result__heading' }, __( 'Tone', 'betweenarguments' ) ) );
			parts.push(
				tone.highlights.length
					? el(
							'ul',
							{ key: 'tl', className: 'betweenarguments-result__list' },
							tone.highlights.map( function ( item, index ) {
								return el( 'li', { key: index }, item.title, ': ', el( 'strong', null, item.label ) );
							} )
					  )
					: el( 'p', { key: 'tn' }, __( 'Nothing stands out in the tone.', 'betweenarguments' ) )
			);
		}

		if ( deep && Array.isArray( deep.strengths ) && deep.strengths.length ) {
			parts.push( el( 'h3', { key: 'sh', className: 'betweenarguments-result__heading' }, __( 'Strengths', 'betweenarguments' ) ) );
			parts.push(
				el(
					'ul',
					{ key: 'sl', className: 'betweenarguments-result__list' },
					deep.strengths.map( function ( item, index ) {
						return el( 'li', { key: index }, item );
					} )
				)
			);
		}

		var method = deep && deep.method && typeof deep.method === 'object' && deep.method.title ? deep.method : null;
		if ( method ) {
			// The analysis method a Premium review applied. The site chooses it; the plugin only shows it.
			parts.push(
				el(
					'p',
					{ key: 'method', className: 'betweenarguments-result__method' },
					el( 'strong', null, __( 'Method:', 'betweenarguments' ) ),
					' ',
					safeUrl( method.url ) ? el( ExternalA, { href: method.url }, String( method.title ) ) : String( method.title ),
					method.reason ? el( 'span', { className: 'betweenarguments-muted' }, ' — ' + String( method.reason ) ) : null
				)
			);
		}

		if ( safeUrl( data.report_url ) ) {
			parts.push( el( 'p', { key: 'report' }, el( ExternalA, { href: data.report_url }, __( 'Open the full report', 'betweenarguments' ) ) ) );
		}
		return el( 'div', { className: 'betweenarguments-result' }, parts );
	}

	/**
	 * A text the site reviews argument by argument (Premium), which only the site can show.
	 *
	 * @param {Object} props { onSite: { reason, message, report_url } }.
	 */
	function OnSite( props ) {
		var onSite = props.onSite || {};
		return el(
			Notice,
			{ status: 'info', isDismissible: false, className: 'betweenarguments-notice' },
			el( 'p', null, onSite.message || __( 'BetweenArguments shows this review on the site.', 'betweenarguments' ) ),
			safeUrl( onSite.report_url ) ? el( 'p', null, el( ExternalA, { href: onSite.report_url, className: 'components-button is-primary' }, __( 'Open on BetweenArguments', 'betweenarguments' ) ) ) : null
		);
	}

	/**
	 * Plan names that include a mode, read from the server's plan list.
	 *
	 * @param {Object} status Status.
	 * @param {string} mode   Mode.
	 * @return {string} Names joined.
	 */
	function plansWith( status, mode ) {
		var plans = ( status && status.plans ) || [];
		return plans
			.filter( function ( plan ) {
				return Array.isArray( plan.modes ) && plan.modes.indexOf( mode ) !== -1;
			} )
			.map( function ( plan ) {
				return plan.name;
			} )
			.join( ', ' );
	}

	function ModePicker( props ) {
		var status = props.status;
		var account = ( status && status.account ) || {};
		var available = account.modes || [ 'quick' ];
		var name = 'betweenarguments-mode-' + props.instance;
		return el(
			'fieldset',
			{ className: 'betweenarguments-modes' },
			// The choices name themselves, so the legend is for screen readers only.
			el( 'legend', { className: 'screen-reader-text' }, __( 'Kind of check', 'betweenarguments' ) ),
			MODES.map( function ( mode ) {
				var locked = available.indexOf( mode ) === -1;
				var id = name + '-' + mode;
				var note = '';
				if ( locked ) {
					var plans = plansWith( status, mode );
					note = plans ? sprintf( /* translators: %s: plan names. */ __( 'Locked: part of %s', 'betweenarguments' ), plans ) : __( 'Locked', 'betweenarguments' );
				} else if ( mode === 'deep' && account.deep && account.deep.limit ) {
					note = sprintf( /* translators: 1: remaining deep reviews, 2: monthly limit. */ __( '%1$s of %2$s left this month', 'betweenarguments' ), num( account.deep.remaining ), num( account.deep.limit ) );
				}
				return el(
					'div',
					{ key: mode, className: 'betweenarguments-mode' + ( locked ? ' is-locked' : '' ) },
					el( 'input', {
						type: 'radio',
						id: id,
						name: name,
						value: mode,
						checked: props.mode === mode,
						onChange: function () {
							setState( { mode: mode } );
						},
						'aria-describedby': note ? id + '-note' : undefined,
					} ),
					el(
						'label',
						{ htmlFor: id },
						locked ? el( 'span', { 'aria-hidden': 'true', className: 'betweenarguments-lock' }, '🔒 ' ) : null,
						modeLabel( mode )
					),
					note ? el( 'span', { id: id + '-note', className: 'betweenarguments-muted betweenarguments-block' }, note ) : null
				);
			} )
		);
	}

	function connectionLine( status ) {
		if ( ! status ) {
			return null;
		}
		var tier = status.account ? tierLabel( status.account.tier, status ) : '';
		if ( status.scope === 'user' ) {
			return sprintf( /* translators: %s: plan, such as "Free account". */ __( 'Checks use your own BetweenArguments connection (%s).', 'betweenarguments' ), tier );
		}
		if ( status.scope === 'site' ) {
			return sprintf( /* translators: %s: plan, such as "Free account". */ __( 'Checks use the site’s BetweenArguments connection (%s).', 'betweenarguments' ), tier );
		}
		return __( 'Not connected: checks run from your browser as a guest, counted per your network. Your text goes from this browser to BetweenArguments.com.', 'betweenarguments' );
	}

	/**
	 * Explains an error from the service, following the contract's table.
	 *
	 * @param {Object} props { outcome, status, onRetry, onMode, offers }.
	 */
	function ErrorView( props ) {
		var error = props.outcome.error || {};
		var code = error.code;
		var status = props.status;
		var extra = [];
		var noticeStatus = 'warning';

		if ( code === 'invalid_token' || props.outcome.reconnect ) {
			var url = connectUrl( status );
			extra.push(
				el(
					'p',
					{ key: 'rc' },
					__( 'The BetweenArguments connection was revoked, so checks now run from your browser as a guest.', 'betweenarguments' ),
					url ? ' ' : null,
					url ? el( 'a', { href: url }, __( 'Reconnect', 'betweenarguments' ) ) : null
				)
			);
		} else if ( code === 'plan_required' ) {
			extra.push( el( Nudge, { key: 'n', upgrade: error.upgrade, status: status } ) );
		} else if ( code === 'cooldown' ) {
			extra.push( el( Nudge, { key: 'n', upgrade: error.upgrade, status: status } ) );
		} else if ( code === 'rate_limited' ) {
			extra.push( el( Nudge, { key: 'n', upgrade: error.upgrade, status: status } ) );
		} else if ( code === 'text_too_long' ) {
			extra.push(
				el(
					'p',
					{ key: 'nums' },
					sprintf( /* translators: 1: length, 2: limit. */ __( 'This text has %1$s characters; the limit is %2$s.', 'betweenarguments' ), num( error.length ), num( error.limit ) )
				)
			);
			extra.push( el( Nudge, { key: 'n', upgrade: error.upgrade, status: status } ) );
			if ( props.offers ) {
				extra.push( el( Fragment, { key: 'o' }, props.offers ) );
			}
		} else if ( code === 'review_slow' ) {
			noticeStatus = 'info';
			if ( safeUrl( error.report_url ) ) {
				extra.push( el( 'p', { key: 'site' }, el( ExternalA, { href: error.report_url, className: 'components-button is-secondary is-compact' }, __( 'Open on BetweenArguments', 'betweenarguments' ) ) ) );
			}
		} else if ( code === 'deep_limit_reached' ) {
			extra.push(
				el(
					'p',
					{ key: 'alt' },
					el( Button, { variant: 'secondary', size: 'small', onClick: function () { props.onMode( 'tone' ); } }, modeLabel( 'tone' ) ),
					' ',
					el( Button, { variant: 'secondary', size: 'small', onClick: function () { props.onMode( 'quick' ); } }, modeLabel( 'quick' ) )
				)
			);
		} else if ( [ 'invalid_token', 'plan_required', 'cooldown', 'rate_limited', 'text_too_long', 'deep_limit_reached', 'analysis_in_progress', 'invalid_request', 'invalid_mode', 'subscription_required', 'analysis_access_paused', 'monthly_limit_reached', 'text_required', 'not_connected', 'review_slow' ].indexOf( code ) === -1 ) {
			// analysis_unavailable, server_error, network trouble and any code this version does not know.
			noticeStatus = 'error';
			extra.push( el( 'p', { key: 'retry' }, el( Button, { variant: 'secondary', size: 'small', onClick: props.onRetry }, __( 'Try again', 'betweenarguments' ) ) ) );
		} else if ( code === 'analysis_in_progress' ) {
			noticeStatus = 'info';
			extra.push( el( 'p', { key: 'wait' }, __( 'This text is already being checked. The plugin will ask again in a moment.', 'betweenarguments' ) ) );
		} else if ( code === 'invalid_request' || code === 'invalid_mode' ) {
			noticeStatus = 'error';
			extra.push( el( 'p', { key: 'bug' }, __( 'This looks like a problem in the plugin. Please report it.', 'betweenarguments' ) ) );
		}
		if ( code === 'monthly_limit_reached' && error.resets_at ) {
			extra.push( el( 'p', { key: 'reset' }, sprintf( /* translators: %s: date. */ __( 'The allowance resets on %s.', 'betweenarguments' ), when( Date.parse( error.resets_at ) / 1000 ) ) ) );
		}

		return el(
			Notice,
			{ status: noticeStatus, isDismissible: false, className: 'betweenarguments-notice' },
			el( 'p', null, error.message || __( 'The check did not work.', 'betweenarguments' ) ),
			extra
		);
	}

	var instances = 0;

	/**
	 * The panel.
	 *
	 * @param {Object} props { postText: string, selection: { text, label } | null, compact: bool }.
	 */
	function Panel( props ) {
		var s = useStore();
		var instance = useRef( ++instances ).current;
		var now = useNow( !! s.running || s.waitUntil > Date.now() );

		useEffect( function () {
			loadStatus( false );
		}, [] );

		var status = s.status;
		var account = ( status && status.account ) || null;
		var postText = props.postText || '';
		var selection = props.selection && props.selection.text ? props.selection : null;
		var target = s.target === 'selection' && selection ? 'selection' : 'post';
		var text = target === 'selection' ? selection.text : postText;
		var length = count( text );
		var limit = account && typeof account.max_length === 'number' ? account.max_length : null;
		var tooLong = limit !== null && length > limit;
		var wait = Math.max( 0, Math.ceil( ( s.waitUntil - now ) / 1000 ) );
		var modeLocked = account ? ( account.modes || [] ).indexOf( s.mode ) === -1 : false;
		var running = s.running;

		function check( scope, body ) {
			runCheck( { text: body, scope: scope, mode: s.mode } );
		}

		if ( ! status && ! s.statusError ) {
			return el( 'div', { className: 'betweenarguments-panel' }, el( Spinner ), ' ', __( 'Loading…', 'betweenarguments' ) );
		}

		var children = [];

		if ( s.statusError ) {
			children.push( el( Notice, { key: 'se', status: 'error', isDismissible: false }, s.statusError ) );
		}
		if ( status && status.error && status.error.message ) {
			children.push( el( Notice, { key: 'me', status: 'warning', isDismissible: false }, status.error.message ) );
		}
		if ( status && ( status.reconnect || ( status.site && status.site.reconnect && status.scope === 'guest' ) || ( status.personal && status.personal.reconnect ) ) ) {
			var rurl = connectUrl( status );
			children.push(
				el(
					Notice,
					{ key: 'rc', status: 'warning', isDismissible: false },
					__( 'The BetweenArguments connection was revoked, so checks now run from your browser as a guest.', 'betweenarguments' ),
					rurl ? ' ' : null,
					rurl ? el( 'a', { href: rurl }, __( 'Reconnect', 'betweenarguments' ) ) : null
				)
			);
		}

		if ( ! props.compact ) {
			children.push( el( 'p', { key: 'conn', className: 'betweenarguments-muted' }, connectionLine( status ) ) );
		}

		children.push( el( ModePicker, { key: 'modes', status: status, mode: s.mode, instance: instance } ) );

		if ( modeLocked ) {
			children.push(
				el(
					'div',
					{ key: 'locked', className: 'betweenarguments-locked' },
					el( 'p', null, sprintf( /* translators: %s: mode name. */ __( '%s is not part of this account.', 'betweenarguments' ), modeLabel( s.mode ) ) ),
					el( Nudge, { upgrade: status && status.upgrade, status: status } )
				)
			);
		} else if ( s.mode === 'deep' ) {
			children.push(
				el(
					'p',
					{ key: 'deepnote', className: 'betweenarguments-muted' },
					account && account.tier === 'premium'
						? __( 'A deep review takes a few minutes and is written in the background. You can keep writing meanwhile.', 'betweenarguments' )
						: __( 'A deep review can take up to two minutes. You can keep writing meanwhile.', 'betweenarguments' )
				)
			);
		}

		if ( selection ) {
			children.push(
				el(
					'fieldset',
					{ key: 'target', className: 'betweenarguments-targets' },
					el( 'legend', null, __( 'What to check', 'betweenarguments' ) ),
					[
						[ 'post', __( 'Whole post', 'betweenarguments' ), count( postText ) ],
						[ 'selection', selection.label, count( selection.text ) ],
					].map( function ( row ) {
						var id = 'betweenarguments-target-' + instance + '-' + row[ 0 ];
						return el(
							'div',
							{ key: row[ 0 ], className: 'betweenarguments-mode' },
							el( 'input', {
								type: 'radio',
								id: id,
								name: 'betweenarguments-target-' + instance,
								checked: target === row[ 0 ],
								onChange: function () {
									setState( { target: row[ 0 ] } );
								},
							} ),
							el( 'label', { htmlFor: id }, row[ 1 ], ' ', el( 'span', { className: 'betweenarguments-muted' }, '(' + sprintf( /* translators: %s: number of characters. */ _n( '%s character', '%s characters', row[ 2 ], 'betweenarguments' ), num( row[ 2 ] ) ) + ')' ) )
						);
					} )
				)
			);
		}

		children.push(
			el(
				'p',
				{ key: 'count', className: 'betweenarguments-count' + ( tooLong ? ' is-over' : '' ), 'aria-live': 'polite' },
				limit !== null
					? sprintf( /* translators: 1: characters in the text, 2: limit. */ __( '%1$s of %2$s characters', 'betweenarguments' ), num( length ), num( limit ) )
					: sprintf( /* translators: %s: number of characters. */ _n( '%s character', '%s characters', length, 'betweenarguments' ), num( length ) )
			)
		);

		var offers = null;
		if ( tooLong ) {
			var part = firstPart( text, limit );
			var selectionFits = selection && target === 'post' && count( selection.text ) <= limit;
			offers = el(
				'div',
				{ className: 'betweenarguments-offers' },
				selectionFits
					? el( Button, { variant: 'secondary', disabled: !! running || wait > 0 || modeLocked, onClick: function () { setState( { target: 'selection' } ); check( 'selection', selection.text ); } }, sprintf( /* translators: %s: label such as "Selected blocks". */ __( 'Check %s instead', 'betweenarguments' ), selection.label.toLowerCase() ) )
					: null,
				el(
					Button,
					{ variant: 'secondary', disabled: !! running || wait > 0 || modeLocked, onClick: function () { check( target === 'post' ? 'first_part' : 'selection', part ); } },
					sprintf( /* translators: %s: number of characters. */ __( 'Check the first part (%s characters)', 'betweenarguments' ), num( count( part ) ) )
				),
				el(
					Button,
					{ variant: 'tertiary', disabled: s.handoff && s.handoff.loading, onClick: function () { startHandoff( text, modeLocked ? 'quick' : s.mode ); } },
					__( 'Continue on BetweenArguments', 'betweenarguments' )
				)
			);
			children.push(
				el(
					'div',
					{ key: 'toolong', className: 'betweenarguments-toolong' },
					el( 'p', null, sprintf( /* translators: 1: length, 2: limit. */ __( 'This text has %1$s characters, more than the %2$s this account can check at once.', 'betweenarguments' ), num( length ), num( limit ) ) ),
					offers,
					el( Nudge, { upgrade: status && status.upgrade, status: status } )
				)
			);
		}

		if ( s.handoff ) {
			if ( s.handoff.loading ) {
				children.push( el( 'p', { key: 'ho' }, el( Spinner ), ' ', __( 'Preparing the link…', 'betweenarguments' ) ) );
			} else if ( s.handoff.url || s.handoff.opened ) {
				var note = s.handoff.shortened
					? sprintf( /* translators: %s: number of characters. */ __( 'The site takes up to %s characters, so the first part was sent. Nothing is analyzed until you press the button there.', 'betweenarguments' ), num( HANDOFF_MAX ) )
					: __( 'Nothing is analyzed until you press the button on the site.', 'betweenarguments' );
				children.push(
					el(
						'p',
						{ key: 'ho', className: 'betweenarguments-handoff', role: 'status' },
						s.handoff.opened
							? el( 'span', null, __( 'Opened on BetweenArguments in a new tab.', 'betweenarguments' ) )
							: el( ExternalA, { href: s.handoff.url, className: 'components-button is-primary' }, __( 'Open on BetweenArguments', 'betweenarguments' ) ),
						el( 'span', { className: 'betweenarguments-muted betweenarguments-block' }, note )
					)
				);
			} else if ( s.handoff.error ) {
				children.push( el( Notice, { key: 'ho', status: 'warning', isDismissible: false }, s.handoff.error.message ) );
			}
		}

		var disabled = !! running || wait > 0 || modeLocked || length === 0 || tooLong;
		children.push(
			el(
				'div',
				{ key: 'go', className: 'betweenarguments-go' },
				el(
					Button,
					{
						variant: 'primary',
						disabled: disabled,
						'aria-disabled': disabled,
						onClick: function () {
							check( target, text );
						},
					},
					target === 'selection' ? __( 'Check the selection', 'betweenarguments' ) : __( 'Check reasoning', 'betweenarguments' )
				),
				length === 0 && ! running ? el( 'span', { className: 'betweenarguments-muted betweenarguments-block' }, __( 'Write something first.', 'betweenarguments' ) ) : null
			)
		);

		if ( wait > 0 && ! running ) {
			children.push(
				el(
					'div',
					{ key: 'wait', className: 'betweenarguments-wait' },
					el( 'p', { role: 'timer', 'aria-live': 'off' }, sprintf( /* translators: %s: time such as 0:42. */ __( 'Next check possible in %s.', 'betweenarguments' ), clock( wait ) ) ),
					s.outcome && s.outcome.error && s.outcome.error.code === 'cooldown' ? null : el( Nudge, { upgrade: status && status.upgrade, status: status } )
				)
			);
		}

		if ( running && running.review ) {
			// A review written in the background (Premium): the server's message, progress and the link to the site.
			var review = running.review;
			var reviewElapsed = ( now - running.started ) / 1000;
			children.push(
				el(
					'div',
					{ key: 'run', className: 'betweenarguments-running is-review', role: 'status' },
					el( Spinner ),
					el(
						'span',
						null,
						review.message || ( review.status === 'splitting' ? __( 'Finding the arguments in this text.', 'betweenarguments' ) : __( 'Writing your deep review.', 'betweenarguments' ) ),
						' ',
						clock( reviewElapsed )
					),
					el( 'progress', { max: 240, value: Math.min( 230, reviewElapsed ), 'aria-label': __( 'Review progress', 'betweenarguments' ) } ),
					el(
						'span',
						{ className: 'betweenarguments-muted betweenarguments-block' },
						__( 'This takes a few minutes. You can keep writing, or close the editor and come back within the hour: the result waits here. It also appears on BetweenArguments as soon as it is written.', 'betweenarguments' )
					),
					safeUrl( review.report_url ) ? el( 'span', { className: 'betweenarguments-block' }, el( ExternalA, { href: review.report_url }, __( 'Open on BetweenArguments', 'betweenarguments' ) ) ) : null
				)
			);
		} else if ( running ) {
			var elapsed = ( now - running.started ) / 1000;
			children.push(
				el(
					'div',
					{ key: 'run', className: 'betweenarguments-running', role: 'status' },
					el( Spinner ),
					running.mode === 'deep'
						? el(
								Fragment,
								null,
								el( 'span', null, sprintf( /* translators: %s: elapsed time such as 0:42. */ __( 'Deep review in progress: %s. It can take up to two minutes.', 'betweenarguments' ), clock( elapsed ) ) ),
								el( 'progress', { max: 120, value: Math.min( 115, elapsed ), 'aria-label': __( 'Deep review progress', 'betweenarguments' ) } )
						  )
						: el( 'span', null, __( 'Checking…', 'betweenarguments' ) )
				)
			);
		}

		var outcome = s.outcome;
		if ( outcome && ! running ) {
			if ( outcome.ok ) {
				var sent = outcome.sent || {};
				var meta = [ modeLabel( sent.mode ) ];
				if ( sent.scope === 'selection' ) {
					meta.push( __( 'selection', 'betweenarguments' ) );
				} else if ( sent.scope === 'first_part' ) {
					meta.push( sprintf( /* translators: %s: number of characters. */ __( 'first %s characters', 'betweenarguments' ), num( sent.text ? count( sent.text ) : sent.length || 0 ) ) );
				}
				children.push(
					el(
						'div',
						{ key: 'out', className: 'betweenarguments-outcome', 'aria-live': 'polite' },
						el( 'p', { className: 'betweenarguments-muted' }, meta.join( ' · ' ), outcome.cached ? ' · ' + __( 'same text as a recent check, so no wait started', 'betweenarguments' ) : '' ),
						outcome.onSite ? el( OnSite, { onSite: outcome.onSite } ) : el( Result, { result: outcome.result } ),
						! s.dismissedNudge ? el( Nudge, { upgrade: outcome.upgrade, status: status, dismissible: true } ) : null
					)
				);
			} else {
				children.push(
					el(
						'div',
						{ key: 'out', 'aria-live': 'polite' },
						el( ErrorView, {
							outcome: outcome,
							status: status,
							offers: offers,
							onRetry: function () {
								// A check picked up after a reload no longer has its text: check the current one.
								if ( outcome.sent && outcome.sent.text ) {
									runCheck( outcome.sent );
								} else {
									check( target, text );
								}
							},
							onMode: function ( mode ) {
								setState( { mode: mode } );
							},
						} )
					)
				);
			}
		} else if ( ! outcome && ! running && status && status.saved && status.saved.result ) {
			var saved = status.saved;
			var savedText = saved.scope === 'first_part' ? firstPart( postText, saved.length ) : postText;
			var changed = fingerprint( savedText ) !== saved.fingerprint;
			children.push(
				el(
					'div',
					{ key: 'saved', className: 'betweenarguments-outcome is-saved' },
					el(
						'p',
						{ className: 'betweenarguments-muted' },
						sprintf( /* translators: 1: date and time, 2: kind of check. */ __( 'Last check: %1$s, %2$s', 'betweenarguments' ), when( saved.checked_at ), modeLabel( saved.mode ) ),
						saved.scope === 'first_part' ? ' · ' + sprintf( /* translators: %s: number of characters. */ __( 'first %s characters', 'betweenarguments' ), num( saved.length ) ) : ''
					),
					changed ? el( Notice, { status: 'info', isDismissible: false }, __( 'The post has changed since this check.', 'betweenarguments' ) ) : null,
					el( Result, { result: saved.result } )
				)
			);
		}

		return el( 'div', { className: 'betweenarguments-panel' + ( props.compact ? ' is-compact' : '' ) }, children );
	}

	window.betweenargumentsPanel = {
		Panel: Panel,
		htmlToText: htmlToText,
		normalize: normalize,
		count: count,
		firstPart: firstPart,
		fingerprint: fingerprint,
	};
} )( window.wp, window.betweenargumentsConfig );

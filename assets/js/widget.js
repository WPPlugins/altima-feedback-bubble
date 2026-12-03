/**
 * Altima Feedback Bubble feedback widget.
 *
 * Vanilla JS, no dependencies. Renders inside a Shadow DOM so theme styles
 * cannot break it (and it cannot break the theme).
 */
( function () {
	'use strict';

	var cfg = window.FeedbackBubbleConfig;
	if ( ! cfg || window.__feedbackBubbleLoaded ) {
		return;
	}
	window.__feedbackBubbleLoaded = true;

	var t = cfg.i18n || {};
	var POS_KEY = 'feedback_bubble_pos';
	var HIDE_KEY = 'feedback_bubble_hidden';

	/* ------------------------------------------------------------------
	 * Console / error capture (attached to every report)
	 * ---------------------------------------------------------------- */
	var consoleLog = [];
	function pushLog( kind, args ) {
		try {
			var msg = Array.prototype.map.call( args, function ( a ) {
				if ( a instanceof Error ) {
					return a.message + ( a.stack ? '\n' + a.stack.split( '\n' ).slice( 1, 4 ).join( '\n' ) : '' );
				}
				if ( typeof a === 'object' ) {
					try { return JSON.stringify( a ).slice( 0, 300 ); } catch ( e ) { return String( a ); }
				}
				return String( a );
			} ).join( ' ' );
			consoleLog.push( '[' + new Date().toISOString().slice( 11, 19 ) + '] ' + kind + ': ' + msg.slice( 0, 900 ) );
			if ( consoleLog.length > 25 ) {
				consoleLog.shift();
			}
		} catch ( e ) {}
	}
	if ( cfg.console ) {
		var origError = console.error;
		console.error = function () {
			pushLog( 'console.error', arguments );
			return origError.apply( console, arguments );
		};
		window.addEventListener( 'error', function ( e ) {
			if ( e && e.message ) {
				pushLog( 'error', [ e.message + ( e.filename ? ' (' + e.filename + ':' + e.lineno + ':' + e.colno + ')' : '' ) ] );
			} else if ( e && e.target && e.target !== window && ( e.target.src || e.target.href ) ) {
				pushLog( 'resource failed', [ ( e.target.tagName || '' ).toLowerCase() + ' ' + ( e.target.src || e.target.href ) ] );
			}
		}, true );
		window.addEventListener( 'unhandledrejection', function ( e ) {
			pushLog( 'unhandled promise', [ e && e.reason ? ( e.reason.message || e.reason ) : 'unknown' ] );
		} );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ---------------------------------------------------------------- */
	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( k ) {
				var v = attrs[ k ];
				if ( v === null || v === undefined || v === false ) {
					return;
				}
				if ( k === 'text' ) {
					node.textContent = v;
				} else if ( k === 'class' ) {
					node.className = v;
				} else if ( k.indexOf( 'on' ) === 0 && typeof v === 'function' ) {
					node.addEventListener( k.slice( 2 ), v );
				} else {
					node.setAttribute( k, v === true ? '' : v );
				}
			} );
		}
		( children || [] ).forEach( function ( c ) {
			if ( c === null || c === undefined || c === false ) {
				return;
			}
			node.appendChild( typeof c === 'string' ? document.createTextNode( c ) : c );
		} );
		return node;
	}

	function icon( name ) {
		var paths = {
			bubble: 'M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-5 4v-4H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zm4 6h8M8 13h5',
			close: 'M6 6l12 12M18 6L6 18',
			camera: 'M4 8h3l2-3h6l2 3h3v11H4zM12 17a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7z',
			video: 'M3 6h12v12H3zM15 10l6-3v10l-6-3z',
			upload: 'M12 16V4M7 9l5-5 5 5M4 20h16',
			target: 'M12 3v4M12 17v4M3 12h4M17 12h4M12 16a4 4 0 1 0 0-8 4 4 0 0 0 0 8z',
			pen: 'M4 20l4-1L19 8l-3-3L5 16zM14 7l3 3',
			box: 'M4 5h16v14H4z',
			undo: 'M9 14L4 9l5-5M4 9h10a6 6 0 0 1 0 12h-3',
			stop: 'M6 6h12v12H6z',
			check: 'M5 12l5 5L20 7'
		};
		var svg = document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
		svg.setAttribute( 'viewBox', '0 0 24 24' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'class', 'fbubble-ico' );
		var p = document.createElementNS( 'http://www.w3.org/2000/svg', 'path' );
		p.setAttribute( 'd', paths[ name ] || '' );
		svg.appendChild( p );
		return svg;
	}

	function store( kind ) {
		try {
			return kind === 'session' ? window.sessionStorage : window.localStorage;
		} catch ( e ) {
			return null;
		}
	}

	function fmtTime( s ) {
		s = Math.max( 0, Math.floor( s ) );
		return Math.floor( s / 60 ) + ':' + ( '0' + ( s % 60 ) ).slice( -2 );
	}

	function fmtDate( iso ) {
		try {
			return new Date( iso ).toLocaleString();
		} catch ( e ) {
			return iso;
		}
	}

	function api( path, opts ) {
		opts = opts || {};
		opts.credentials = 'same-origin';
		opts.headers = opts.headers || {};
		if ( cfg.nonce ) {
			opts.headers[ 'X-WP-Nonce' ] = cfg.nonce;
		}
		return fetch( cfg.restUrl + path, opts ).then( function ( res ) {
			return res.json().catch( function () {
				return {};
			} ).then( function ( data ) {
				if ( ! res.ok ) {
					var err = new Error( ( data && data.message ) || t.error );
					err.status = res.status;
					throw err;
				}
				return data;
			} );
		} );
	}

	/* ------------------------------------------------------------------
	 * Shadow host
	 * ---------------------------------------------------------------- */
	if ( store( 'session' ) && store( 'session' ).getItem( HIDE_KEY ) ) {
		return;
	}

	var host = el( 'div', { id: 'altima-feedback-bubble-root', 'data-altima-feedback-bubble': '1' } );
	host.style.cssText = 'position:fixed;top:0;left:0;width:0;height:0;z-index:2147483000;';
	var root = host.attachShadow ? host.attachShadow( { mode: 'open' } ) : host;
	var wrap = el( 'div', { class: 'fbubble' } );
	wrap.style.setProperty( '--fbubble', cfg.color || '#2563eb' );
	wrap.style.visibility = 'hidden'; // Until the stylesheet is in, so nothing flashes unstyled.
	var sheet = el( 'link', { rel: 'stylesheet', href: cfg.cssUrl } );
	sheet.addEventListener( 'load', function () {
		wrap.style.visibility = '';
		placeBubble();
	} );
	sheet.addEventListener( 'error', function () {
		wrap.style.visibility = '';
	} );
	root.appendChild( sheet );
	root.appendChild( wrap );

	/* ------------------------------------------------------------------
	 * Bubble (draggable)
	 * ---------------------------------------------------------------- */
	var SIZE = 56;
	var bubble = el( 'button', {
		type: 'button',
		class: 'fbubble-bubble',
		'aria-label': t.open,
		title: t.open + ' — ' + t.dragHint
	}, [ icon( 'bubble' ), cfg.label ? el( 'span', { class: 'fbubble-bubble-label', text: cfg.label } ) : null ] );
	var hideBtn = el( 'button', { type: 'button', class: 'fbubble-hide', 'aria-label': t.hide, title: t.hide }, [ icon( 'close' ) ] );
	var bubbleWrap = el( 'div', { class: 'fbubble-bubble-wrap' }, [ bubble, hideBtn ] );
	wrap.appendChild( bubbleWrap );

	var pos = null;
	function defaultPos() {
		var p = cfg.position || 'bottom-right';
		return {
			x: p.indexOf( 'left' ) !== -1 ? 0.0 : 1.0,
			y: p.indexOf( 'middle' ) !== -1 ? 0.5 : 1.0
		};
	}
	try {
		pos = JSON.parse( ( store() && store().getItem( POS_KEY ) ) || 'null' );
	} catch ( e ) {
		pos = null;
	}
	if ( ! pos || typeof pos.x !== 'number' ) {
		pos = defaultPos();
	}

	var MARGIN = 16;
	function placeBubble() {
		var w = bubbleWrap.offsetWidth || SIZE;
		var h = bubbleWrap.offsetHeight || SIZE;
		var maxX = window.innerWidth - w - MARGIN;
		var maxY = window.innerHeight - h - MARGIN;
		var x = Math.round( MARGIN + pos.x * ( maxX - MARGIN ) );
		var y = Math.round( MARGIN + pos.y * ( maxY - MARGIN ) );
		y = avoidFixedBars( x, y, w, h );
		bubbleWrap.style.left = x + 'px';
		bubbleWrap.style.top = y + 'px';
		wrap.classList.toggle( 'fbubble-on-left', pos.x < 0.5 );
		if ( panelOpen ) {
			placePanel();
		}
	}

	// If a fixed bar of the site (a cookie banner, a bottom menu) is under the bubble in the lower
	// half of the screen, show the bubble just above it so it does not cover the bar's buttons.
	function avoidFixedBars( x, y, w, h ) {
		if ( ! document.elementsFromPoint ) {
			return y;
		}
		var points = [ [ x + w / 2, y + h / 2 ], [ x + 4, y + h - 4 ], [ x + w - 4, y + h - 4 ] ];
		var top = Infinity;
		points.forEach( function ( pt ) {
			var list = document.elementsFromPoint( pt[ 0 ], pt[ 1 ] );
			for ( var i = 0; i < list.length; i++ ) {
				var node = list[ i ];
				if ( node === host || node === document.body || node === document.documentElement ) {
					continue;
				}
				// Find the biggest box (up to a fixed or sticky one) that sits at the bottom of the
				// screen and is not taller than 60% of it: the banner card, not a full-screen overlay.
				var vh = window.innerHeight;
				var best = null;
				for ( var n = node; n && n !== document.body; n = n.parentElement ) {
					var r = n.getBoundingClientRect();
					if ( r.height < vh * 0.6 && r.bottom >= vh - 60 ) {
						best = r;
					}
					var cs = window.getComputedStyle( n );
					if ( 'fixed' === cs.position || 'sticky' === cs.position ) {
						if ( best ) {
							top = Math.min( top, best.top );
						}
						break;
					}
				}
				break;
			}
		} );
		if ( top !== Infinity ) {
			y = Math.max( MARGIN, Math.round( top - h - 8 ) );
		}
		return y;
	}
	// Banners come and go after the page loads, so check again now and then.
	window.setInterval( function () {
		if ( ! drag && ! document.hidden ) {
			placeBubble();
		}
	}, 1500 );

	var drag = null;
	bubble.addEventListener( 'pointerdown', function ( e ) {
		if ( e.button !== 0 ) {
			return;
		}
		var r = bubbleWrap.getBoundingClientRect();
		drag = { sx: e.clientX, sy: e.clientY, ox: e.clientX - r.left, oy: e.clientY - r.top, moved: false };
		try { bubble.setPointerCapture( e.pointerId ); } catch ( err ) {}
	} );
	bubble.addEventListener( 'pointermove', function ( e ) {
		if ( ! drag ) {
			return;
		}
		if ( ! drag.moved && Math.abs( e.clientX - drag.sx ) + Math.abs( e.clientY - drag.sy ) < 6 ) {
			return;
		}
		drag.moved = true;
		wrap.classList.add( 'fbubble-dragging' );
		var w = bubbleWrap.offsetWidth;
		var h = bubbleWrap.offsetHeight;
		var x = Math.min( Math.max( MARGIN, e.clientX - drag.ox ), window.innerWidth - w - MARGIN );
		var y = Math.min( Math.max( MARGIN, e.clientY - drag.oy ), window.innerHeight - h - MARGIN );
		pos = {
			x: ( x - MARGIN ) / Math.max( 1, window.innerWidth - w - 2 * MARGIN ),
			y: ( y - MARGIN ) / Math.max( 1, window.innerHeight - h - 2 * MARGIN )
		};
		placeBubble();
	} );
	bubble.addEventListener( 'pointerup', function () {
		if ( ! drag ) {
			return;
		}
		var moved = drag.moved;
		drag = null;
		wrap.classList.remove( 'fbubble-dragging' );
		if ( moved ) {
			// Snap to the nearest side so it never covers the middle of the page.
			pos.x = pos.x < 0.5 ? 0 : 1;
			placeBubble();
			if ( store() ) {
				store().setItem( POS_KEY, JSON.stringify( pos ) );
			}
		} else {
			togglePanel();
		}
	} );
	bubble.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Enter' || e.key === ' ' ) {
			e.preventDefault();
			togglePanel();
		}
	} );
	hideBtn.addEventListener( 'click', function () {
		if ( store( 'session' ) ) {
			store( 'session' ).setItem( HIDE_KEY, '1' );
		}
		host.remove();
	} );
	window.addEventListener( 'resize', placeBubble );

	/* ------------------------------------------------------------------
	 * Panel
	 * ---------------------------------------------------------------- */
	var panelOpen = false;
	var panel = el( 'div', { class: 'fbubble-panel', role: 'dialog', 'aria-modal': 'false', 'aria-label': t.open, hidden: true } );
	wrap.appendChild( panel );

	function placePanel() {
		var b = bubbleWrap.getBoundingClientRect();
		var vw = window.innerWidth;
		var vh = window.innerHeight;
		if ( vw < 520 ) {
			panel.style.cssText = '';
			panel.classList.add( 'fbubble-sheet' );
			return;
		}
		panel.classList.remove( 'fbubble-sheet' );
		var pw = Math.min( 380, vw - 32 );
		var left = b.left + b.width / 2 < vw / 2 ? b.left : b.right - pw;
		left = Math.max( 16, Math.min( left, vw - pw - 16 ) );
		var style = 'left:' + left + 'px;width:' + pw + 'px;';
		if ( b.top > vh / 2 ) {
			style += 'bottom:' + ( vh - b.top + 12 ) + 'px;max-height:' + ( b.top - 28 ) + 'px;';
		} else {
			style += 'top:' + ( b.bottom + 12 ) + 'px;max-height:' + ( vh - b.bottom - 28 ) + 'px;';
		}
		panel.style.cssText = style;
	}

	function openPanel() {
		panelOpen = true;
		if ( ! formStartedAt ) {
			formStartedAt = Date.now();
			fetchStamp();
		}
		renderCaptcha();
		panel.hidden = false;
		wrap.classList.add( 'fbubble-open' );
		placePanel();
		var first = panel.querySelector( '.fbubble-chip input:checked' ) || panel.querySelector( 'input,textarea,button' );
		if ( first ) {
			setTimeout( function () {
				first.focus();
			}, 30 );
		}
	}
	function closePanel() {
		panelOpen = false;
		panel.hidden = true;
		wrap.classList.remove( 'fbubble-open' );
	}
	function togglePanel() {
		if ( panelOpen ) {
			closePanel();
		} else if ( cfg.autoShot && cfg.shotLib && ! autoShotTaken && ! state.shot ) {
			// First open of a new report: capture what the visitor is looking at. The widget itself is left
			// out of the capture, so the panel opens at once and the screenshot appears when it is ready.
			autoShotTaken = true;
			captureInBackground();
			openPanel();
		} else {
			openPanel();
		}
	}
	document.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Escape' && panelOpen && ! picking ) {
			closePanel();
			bubble.focus();
		}
	} );

	// Header + tabs.
	var tabNew = el( 'button', { type: 'button', class: 'fbubble-tab is-active', text: t.newReport } );
	var tabMine = cfg.loggedIn ? el( 'button', { type: 'button', class: 'fbubble-tab', text: t.myReports } ) : null;
	var closeBtn = el( 'button', { type: 'button', class: 'fbubble-x', 'aria-label': t.close, onclick: function () {
		closePanel();
		bubble.focus();
	} }, [ icon( 'close' ) ] );
	panel.appendChild( el( 'div', { class: 'fbubble-head' }, [ el( 'div', { class: 'fbubble-tabs' }, [ tabNew, tabMine ] ), closeBtn ] ) );

	var viewNew = el( 'div', { class: 'fbubble-body' } );
	var viewMine = el( 'div', { class: 'fbubble-body', hidden: true } );
	panel.appendChild( viewNew );
	panel.appendChild( viewMine );

	function showTab( which ) {
		tabNew.classList.toggle( 'is-active', which === 'new' );
		if ( tabMine ) {
			tabMine.classList.toggle( 'is-active', which === 'mine' );
		}
		viewNew.hidden = which !== 'new';
		viewMine.hidden = which !== 'mine';
		if ( which === 'mine' ) {
			loadMine();
		}
	}
	tabNew.addEventListener( 'click', function () {
		showTab( 'new' );
	} );
	if ( tabMine ) {
		tabMine.addEventListener( 'click', function () {
			showTab( 'mine' );
		} );
	}

	/* ------------------------------------------------------------------
	 * New report form
	 * ---------------------------------------------------------------- */
	var state = { shot: null, video: null, videoUrl: '', element: null };
	var form = el( 'form', { class: 'fbubble-form', novalidate: true } );
	viewNew.appendChild( form );

	// Types.
	var chips = el( 'div', { class: 'fbubble-chips', role: 'radiogroup', 'aria-label': t.whatKind } );
	( cfg.types || [] ).forEach( function ( ty, i ) {
		chips.appendChild( el( 'label', { class: 'fbubble-chip' }, [
			el( 'input', { type: 'radio', name: 'type', value: ty.value, checked: i === 0 } ),
			el( 'span', { text: ty.label } )
		] ) );
	} );
	form.appendChild( el( 'p', { class: 'fbubble-label', text: t.whatKind } ) );
	form.appendChild( chips );

	var titleIn = el( 'input', { type: 'text', name: 'title', maxlength: '200', placeholder: t.titlePh } );
	var descIn = el( 'textarea', { name: 'description', rows: '4', placeholder: t.descPh } );
	form.appendChild( el( 'label', { class: 'fbubble-field' }, [ el( 'span', { text: t.title } ), titleIn ] ) );
	form.appendChild( el( 'label', { class: 'fbubble-field' }, [ el( 'span', { text: t.description } ), descIn ] ) );

	var prioIn = null;
	if ( cfg.priorities && cfg.priorities.length ) {
		prioIn = el( 'select', { name: 'priority' } );
		cfg.priorities.forEach( function ( p ) {
			prioIn.appendChild( el( 'option', { value: p.value, text: p.label, selected: p.value === 'normal' } ) );
		} );
		form.appendChild( el( 'label', { class: 'fbubble-field fbubble-inline' }, [ el( 'span', { text: t.priority } ), prioIn ] ) );
	}

	var nameIn = null;
	var emailIn = null;
	if ( cfg.guestEmail !== 'hidden' ) {
		nameIn = el( 'input', { type: 'text', name: 'name', maxlength: '120', autocomplete: 'name' } );
		emailIn = el( 'input', { type: 'email', name: 'email', autocomplete: 'email', required: cfg.guestEmail === 'required' } );
		form.appendChild( el( 'div', { class: 'fbubble-row' }, [
			el( 'label', { class: 'fbubble-field' }, [ el( 'span', { text: t.name + ' ' + t.optional } ), nameIn ] ),
			el( 'label', { class: 'fbubble-field' }, [ el( 'span', { text: t.email + ( cfg.guestEmail === 'required' ? '' : ' ' + t.optional ) } ), emailIn ] )
		] ) );
	}

	// Honeypot.
	var honey = el( 'input', { type: 'text', name: 'website', tabindex: '-1', autocomplete: 'off', class: 'fbubble-hp', 'aria-hidden': 'true' } );
	form.appendChild( honey );

	// Attachments.
	var tools = el( 'div', { class: 'fbubble-tools' } );
	var canCapture = !! ( navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia );
	var micBox = null;
	if ( cfg.screenshot && ( cfg.shotLib || canCapture ) ) {
		tools.appendChild( el( 'button', { type: 'button', class: 'fbubble-tool', onclick: takeScreenshot }, [ icon( 'camera' ), t.screenshot ] ) );
	}
	if ( cfg.video && canCapture && window.MediaRecorder ) {
		tools.appendChild( el( 'button', { type: 'button', class: 'fbubble-tool', onclick: startRecording }, [ icon( 'video' ), t.record ] ) );
	}
	var fileIn = null;
	if ( cfg.upload ) {
		fileIn = el( 'input', { type: 'file', accept: 'image/png,image/jpeg,image/webp', hidden: true } );
		fileIn.addEventListener( 'change', function () {
			var f = fileIn.files && fileIn.files[ 0 ];
			fileIn.value = '';
			if ( ! f ) {
				return;
			}
			if ( f.size > cfg.maxMb * 1048576 ) {
				return say( t.tooBig, true );
			}
			var img = new Image();
			img.onload = function () {
				loadEditor( img );
				URL.revokeObjectURL( img.src );
			};
			img.src = URL.createObjectURL( f );
		} );
		tools.appendChild( fileIn );
		tools.appendChild( el( 'button', { type: 'button', class: 'fbubble-tool', onclick: function () {
			fileIn.click();
		} }, [ icon( 'upload' ), t.upload ] ) );
	}
	if ( cfg.pick ) {
		tools.appendChild( el( 'button', { type: 'button', class: 'fbubble-tool', onclick: startPick }, [ icon( 'target' ), t.pick ] ) );
	}
	if ( tools.childNodes.length ) {
		form.appendChild( el( 'p', { class: 'fbubble-label', text: t.attach } ) );
		form.appendChild( tools );
		if ( cfg.video && cfg.audio && canCapture && window.MediaRecorder ) {
			micBox = el( 'input', { type: 'checkbox' } );
			form.appendChild( el( 'label', { class: 'fbubble-check' }, [ micBox, el( 'span', { text: t.withMic } ) ] ) );
		}
	}

	var previews = el( 'div', { class: 'fbubble-previews' } );
	form.appendChild( previews );

	form.appendChild( el( 'p', { class: 'fbubble-note', text: t.autoInfo } ) );
	var msg = el( 'p', { class: 'fbubble-msg', role: 'status', 'aria-live': 'polite' } );
	form.appendChild( msg );
	// Security check (Cloudflare Turnstile) for visitors. It must render in the page itself, not inside
	// this widget's shadow DOM, so its box lives in the host element and is shown here through a slot.
	var captchaBox = null;
	var captchaId = null;
	var captchaToken = '';
	if ( cfg.turnstile ) {
		form.appendChild( el( 'div', { class: 'fbubble-captcha' }, [ el( 'slot', { name: 'captcha' } ) ] ) );
		captchaBox = el( 'div', { slot: 'captcha' } );
		host.appendChild( captchaBox );
	}
	function renderCaptcha() {
		if ( ! captchaBox || null !== captchaId || ! window.turnstile ) {
			return;
		}
		captchaId = window.turnstile.render( captchaBox, {
			sitekey: cfg.turnstile,
			callback: function ( token ) {
				captchaToken = token;
			},
			'expired-callback': function () {
				captchaToken = '';
			}
		} );
	}
	function resetCaptcha() {
		captchaToken = '';
		if ( null !== captchaId && window.turnstile ) {
			window.turnstile.reset( captchaId );
		}
	}

	var sendBtn = el( 'button', { type: 'submit', class: 'fbubble-send', text: t.send } );
	form.appendChild( sendBtn );
	var formStartedAt = 0;
	var formStamp = '';

	// 1.1.1: a signed server time for the spam time trap (visitors only; signed-in users skip that check).
	function fetchStamp() {
		formStamp = '';
		if ( cfg.loggedIn ) {
			return;
		}
		api( '/form-stamp' ).then( function ( data ) {
			formStamp = ( data && data.stamp ) || '';
		} ).catch( function () {} );
	}

	function say( text, isError ) {
		msg.textContent = text || '';
		msg.classList.toggle( 'is-error', !! isError );
	}

	/* ---------------- Screenshot + annotation ---------------- */
	var editor = null;

	function hideUi( hide ) {
		host.style.visibility = hide ? 'hidden' : '';
	}

	var autoShotTaken = false;
	var shotLibLoading = null;

	// Load the bundled page-capture library only when it is first needed.
	function loadShotLib() {
		if ( window.modernScreenshot ) {
			return Promise.resolve( window.modernScreenshot );
		}
		if ( ! shotLibLoading ) {
			shotLibLoading = new Promise( function ( resolve, reject ) {
				var s = document.createElement( 'script' );
				s.src = cfg.shotLib;
				s.async = true;
				s.onload = function () {
					if ( window.modernScreenshot ) {
						resolve( window.modernScreenshot );
					} else {
						reject( new Error( 'no library' ) );
					}
				};
				s.onerror = function () {
					shotLibLoading = null;
					reject( new Error( 'load failed' ) );
				};
				document.head.appendChild( s );
			} );
		}
		return shotLibLoading;
	}

	// Draw exactly what is visible in the window (without this widget), with no permission prompt.
	function captureView() {
		var vw = document.documentElement.clientWidth || window.innerWidth;
		var vh = window.innerHeight;
		var sx = window.scrollX || window.pageXOffset || 0;
		var sy = window.scrollY || window.pageYOffset || 0;
		var bg = window.getComputedStyle( document.body ).backgroundColor;
		if ( ! bg || 'rgba(0, 0, 0, 0)' === bg || 'transparent' === bg ) {
			bg = window.getComputedStyle( document.documentElement ).backgroundColor;
		}
		if ( ! bg || 'rgba(0, 0, 0, 0)' === bg || 'transparent' === bg ) {
			bg = '#ffffff';
		}
		return loadShotLib().then( function ( ms ) {
			return ms.domToCanvas( document.documentElement, {
				width: vw,
				height: vh,
				scale: Math.min( window.devicePixelRatio || 1, 2 ),
				backgroundColor: bg,
				timeout: 2500,
				drawImageInterval: 0,
				maximumCanvasSize: 8192,
				// Shift the page with margins rather than a transform, so fixed bars (headers, cookie
				// banners) stay where the visitor sees them. Also works when <html> is the scroll box.
				style: { marginTop: ( -sy ) + 'px', marginLeft: ( -sx ) + 'px', overflow: 'visible', height: 'auto', maxHeight: 'none' },
				filter: function ( node ) {
					// Leave out this widget, anything hidden, and anything outside the visible area:
					// it is not in the screenshot anyway, and skipping it keeps big pages fast.
					if ( node === host ) {
						return false;
					}
					if ( 1 !== node.nodeType ) {
						return true;
					}
					var cs = window.getComputedStyle( node );
					if ( 'none' === cs.display || 'hidden' === cs.visibility || 'collapse' === cs.visibility || '0' === cs.opacity ) {
						return false;
					}
					var r = node.getBoundingClientRect();
					if ( 0 === r.width && 0 === r.height ) {
						return true;
					}
					return ! ( r.bottom < 0 || r.top > vh || r.right < 0 || r.left > vw );
				},
				onCloneEachNode: function ( node ) {
					// Never put passwords or card numbers into a screenshot.
					if ( node && 'INPUT' === node.nodeName ) {
						var type = ( node.getAttribute( 'type' ) || '' ).toLowerCase();
						var ac = ( node.getAttribute( 'autocomplete' ) || '' ).toLowerCase();
						if ( 'password' === type || 0 === ac.indexOf( 'cc-' ) ) {
							node.value = '';
							node.setAttribute( 'value', '' );
						}
					}
				}
			} );
		} );
	}

	var capturing = false;

	// Capture while the panel stays open (the widget is left out of the capture), with a placeholder.
	function captureInBackground( onFail ) {
		if ( capturing ) {
			return;
		}
		capturing = true;
		var old = previews.querySelector( '.fbubble-shot' );
		if ( old ) {
			old.remove();
		}
		var ph = el( 'div', { class: 'fbubble-card fbubble-shot-wait', role: 'status' }, [ el( 'span', { class: 'fbubble-spin' } ), el( 'span', { text: t.capturing } ) ] );
		previews.insertBefore( ph, previews.firstChild );
		captureView().then( function ( canvas ) {
			ph.remove();
			loadEditor( canvas );
		} ).catch( function () {
			ph.remove();
			if ( onFail ) {
				onFail();
			}
		} ).then( function () {
			capturing = false;
		} );
	}

	function takeScreenshot() {
		if ( cfg.shotLib ) {
			captureInBackground( function () {
				if ( canCapture ) {
					takeScreenCapture();
				} else {
					say( t.captureFail, true );
				}
			} );
			return;
		}
		takeScreenCapture();
	}

	// Fallback: the browser's own screen capture (asks the visitor what to share).
	function takeScreenCapture() {
		say( t.captureHint );
		hideUi( true );
		navigator.mediaDevices.getDisplayMedia( {
			video: { displaySurface: 'browser' },
			audio: false,
			preferCurrentTab: true,
			selfBrowserSurface: 'include'
		} ).then( function ( stream ) {
			var v = document.createElement( 'video' );
			v.muted = true;
			v.playsInline = true;
			v.srcObject = stream;
			return v.play().then( function () {
				return new Promise( function ( resolve ) {
					// Give the browser's "sharing" banner a moment to settle.
					setTimeout( resolve, 350 );
				} );
			} ).then( function () {
				var c = document.createElement( 'canvas' );
				c.width = v.videoWidth;
				c.height = v.videoHeight;
				c.getContext( '2d' ).drawImage( v, 0, 0 );
				stream.getTracks().forEach( function ( tr ) {
					tr.stop();
				} );
				hideUi( false );
				say( '' );
				loadEditor( c );
				openPanel();
			} );
		} ).catch( function () {
			hideUi( false );
			say( t.captureFail, true );
		} );
	}

	function loadEditor( source ) {
		var maxW = 1920;
		var sw = source.width || source.naturalWidth;
		var sh = source.height || source.naturalHeight;
		var scale = sw > maxW ? maxW / sw : 1;
		var base = document.createElement( 'canvas' );
		base.width = Math.round( sw * scale );
		base.height = Math.round( sh * scale );
		base.getContext( '2d' ).drawImage( source, 0, 0, base.width, base.height );

		var canvas = el( 'canvas', { class: 'fbubble-canvas' } );
		canvas.width = base.width;
		canvas.height = base.height;
		var ctx = canvas.getContext( '2d' );

		editor = { base: base, canvas: canvas, ctx: ctx, shapes: [], tool: 'pen', current: null };
		redraw();

		var penBtn = el( 'button', { type: 'button', class: 'fbubble-mini is-active', title: t.pen }, [ icon( 'pen' ), t.pen ] );
		var boxBtn = el( 'button', { type: 'button', class: 'fbubble-mini', title: t.box }, [ icon( 'box' ), t.box ] );
		var undoBtn = el( 'button', { type: 'button', class: 'fbubble-mini', title: t.undo }, [ icon( 'undo' ), t.undo ] );
		var rmBtn = el( 'button', { type: 'button', class: 'fbubble-mini fbubble-danger', text: t.remove } );
		penBtn.onclick = function () {
			editor.tool = 'pen';
			penBtn.classList.add( 'is-active' );
			boxBtn.classList.remove( 'is-active' );
		};
		boxBtn.onclick = function () {
			editor.tool = 'box';
			boxBtn.classList.add( 'is-active' );
			penBtn.classList.remove( 'is-active' );
		};
		undoBtn.onclick = function () {
			editor.shapes.pop();
			redraw();
		};
		rmBtn.onclick = function () {
			editor = null;
			state.shot = null;
			card.remove();
		};

		function pt( e ) {
			var r = canvas.getBoundingClientRect();
			return { x: ( e.clientX - r.left ) * ( canvas.width / r.width ), y: ( e.clientY - r.top ) * ( canvas.height / r.height ) };
		}
		canvas.addEventListener( 'pointerdown', function ( e ) {
			try { canvas.setPointerCapture( e.pointerId ); } catch ( err ) {}
			var p = pt( e );
			editor.current = editor.tool === 'pen' ? { kind: 'pen', pts: [ p ] } : { kind: 'box', a: p, b: p };
			editor.shapes.push( editor.current );
		} );
		canvas.addEventListener( 'pointermove', function ( e ) {
			if ( ! editor || ! editor.current ) {
				return;
			}
			var p = pt( e );
			if ( editor.current.kind === 'pen' ) {
				editor.current.pts.push( p );
			} else {
				editor.current.b = p;
			}
			redraw();
		} );
		canvas.addEventListener( 'pointerup', function () {
			if ( editor ) {
				editor.current = null;
			}
		} );

		var existing = previews.querySelector( '.fbubble-shot' );
		if ( existing ) {
			existing.remove();
		}
		var card = el( 'div', { class: 'fbubble-card fbubble-shot' }, [
			el( 'p', { class: 'fbubble-hint', text: t.annotate } ),
			canvas,
			el( 'div', { class: 'fbubble-mini-row' }, [ penBtn, boxBtn, undoBtn, rmBtn ] )
		] );
		previews.insertBefore( card, previews.firstChild );
		state.shot = true;
	}

	function redraw() {
		var c = editor.ctx;
		var w = editor.canvas.width;
		c.clearRect( 0, 0, w, editor.canvas.height );
		c.drawImage( editor.base, 0, 0 );
		c.strokeStyle = '#ef4444';
		c.lineJoin = 'round';
		c.lineCap = 'round';
		c.lineWidth = Math.max( 3, w / 260 );
		editor.shapes.forEach( function ( s ) {
			c.beginPath();
			if ( s.kind === 'pen' ) {
				s.pts.forEach( function ( p, i ) {
					if ( i ) {
						c.lineTo( p.x, p.y );
					} else {
						c.moveTo( p.x, p.y );
					}
				} );
			} else {
				c.rect( Math.min( s.a.x, s.b.x ), Math.min( s.a.y, s.b.y ), Math.abs( s.b.x - s.a.x ), Math.abs( s.b.y - s.a.y ) );
			}
			c.stroke();
		} );
	}

	function shotBlob() {
		return new Promise( function ( resolve ) {
			if ( ! editor ) {
				return resolve( null );
			}
			editor.canvas.toBlob( function ( b ) {
				resolve( b );
			}, 'image/jpeg', 0.9 );
		} );
	}

	/* ---------------- Screen recording ---------------- */
	var rec = null;
	var recPill = el( 'div', { class: 'fbubble-rec', hidden: true, role: 'status' } );
	var recTime = el( 'span', { class: 'fbubble-rec-time', text: '0:00' } );
	var recStop = el( 'button', { type: 'button', class: 'fbubble-rec-stop' }, [ icon( 'stop' ), t.stop ] );
	recPill.appendChild( el( 'span', { class: 'fbubble-rec-dot' } ) );
	recPill.appendChild( el( 'span', { text: t.recording } ) );
	recPill.appendChild( recTime );
	recPill.appendChild( recStop );
	wrap.appendChild( recPill );
	recStop.addEventListener( 'click', stopRecording );

	function pickMime() {
		var list = [ 'video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm', 'video/mp4' ];
		for ( var i = 0; i < list.length; i++ ) {
			if ( window.MediaRecorder.isTypeSupported && window.MediaRecorder.isTypeSupported( list[ i ] ) ) {
				return list[ i ];
			}
		}
		return '';
	}

	function startRecording() {
		if ( rec ) {
			return;
		}
		say( t.captureHint );
		var wantMic = micBox && micBox.checked;
		var screenStream;
		navigator.mediaDevices.getDisplayMedia( {
			video: { displaySurface: 'browser', frameRate: 24 },
			audio: false,
			preferCurrentTab: true,
			selfBrowserSurface: 'include'
		} ).then( function ( s ) {
			screenStream = s;
			if ( ! wantMic ) {
				return null;
			}
			return navigator.mediaDevices.getUserMedia( { audio: true } ).catch( function () {
				return null;
			} );
		} ).then( function ( mic ) {
			var tracks = screenStream.getVideoTracks();
			if ( mic ) {
				tracks = tracks.concat( mic.getAudioTracks() );
			}
			var combined = new MediaStream( tracks );
			var mime = pickMime();
			var mr = new window.MediaRecorder( combined, mime ? { mimeType: mime, videoBitsPerSecond: 1500000 } : undefined );
			var chunks = [];
			mr.ondataavailable = function ( e ) {
				if ( e.data && e.data.size ) {
					chunks.push( e.data );
				}
			};
			mr.onstop = function () {
				combined.getTracks().forEach( function ( tr ) {
					tr.stop();
				} );
				screenStream.getTracks().forEach( function ( tr ) {
					tr.stop();
				} );
				clearInterval( rec.timer );
				rec = null;
				recPill.hidden = true;
				bubbleWrap.hidden = false;
				var blob = new Blob( chunks, { type: ( mime || 'video/webm' ).split( ';' )[ 0 ] } );
				if ( blob.size > cfg.maxMb * 1048576 ) {
					say( t.tooBig, true );
				} else {
					say( '' );
					setVideo( blob );
				}
				openPanel();
			};
			// User pressed the browser's own "Stop sharing".
			screenStream.getVideoTracks()[ 0 ].addEventListener( 'ended', stopRecording );

			rec = { mr: mr, started: Date.now(), timer: null };
			rec.timer = setInterval( function () {
				var s = ( Date.now() - rec.started ) / 1000;
				recTime.textContent = fmtTime( s ) + ' / ' + fmtTime( cfg.maxSeconds );
				if ( s >= cfg.maxSeconds ) {
					stopRecording();
				}
			}, 250 );
			mr.start( 1000 );
			closePanel();
			bubbleWrap.hidden = true;
			recPill.hidden = false;
			recStop.focus();
		} ).catch( function () {
			if ( screenStream ) {
				screenStream.getTracks().forEach( function ( tr ) {
					tr.stop();
				} );
			}
			say( t.captureFail, true );
		} );
	}

	function stopRecording() {
		if ( rec && rec.mr.state !== 'inactive' ) {
			rec.mr.stop();
		}
	}

	function setVideo( blob ) {
		if ( state.videoUrl ) {
			URL.revokeObjectURL( state.videoUrl );
		}
		state.video = blob;
		state.videoUrl = URL.createObjectURL( blob );
		var old = previews.querySelector( '.fbubble-vid' );
		if ( old ) {
			old.remove();
		}
		var rm = el( 'button', { type: 'button', class: 'fbubble-mini fbubble-danger', text: t.remove } );
		var card = el( 'div', { class: 'fbubble-card fbubble-vid' }, [
			el( 'video', { src: state.videoUrl, controls: true, playsinline: true, preload: 'metadata' } ),
			el( 'div', { class: 'fbubble-mini-row' }, [ el( 'span', { class: 'fbubble-hint', text: ( blob.size / 1048576 ).toFixed( 1 ) + ' MB' } ), rm ] )
		] );
		rm.onclick = function () {
			URL.revokeObjectURL( state.videoUrl );
			state.video = null;
			state.videoUrl = '';
			card.remove();
		};
		previews.appendChild( card );
	}

	/* ---------------- Element picker ---------------- */
	var picking = false;
	var pickBox = el( 'div', { class: 'fbubble-pickbox', hidden: true } );
	var pickTip = el( 'div', { class: 'fbubble-picktip', hidden: true, text: t.pickHint } );
	wrap.appendChild( pickBox );
	wrap.appendChild( pickTip );
	var pickTarget = null;

	function cssPath( node ) {
		var parts = [];
		while ( node && node.nodeType === 1 && node !== document.documentElement && parts.length < 6 ) {
			if ( node.id && /^[A-Za-z][\w-]*$/.test( node.id ) ) {
				parts.unshift( '#' + node.id );
				break;
			}
			var part = node.tagName.toLowerCase();
			var cls = Array.prototype.filter.call( node.classList || [], function ( c ) {
				return /^[A-Za-z_-][\w-]*$/.test( c ) && c.length < 40;
			} ).slice( 0, 2 );
			if ( cls.length ) {
				part += '.' + cls.join( '.' );
			}
			var parent = node.parentElement;
			if ( parent ) {
				var same = Array.prototype.filter.call( parent.children, function ( c ) {
					return c.tagName === node.tagName;
				} );
				if ( same.length > 1 ) {
					part += ':nth-of-type(' + ( same.indexOf( node ) + 1 ) + ')';
				}
			}
			parts.unshift( part );
			node = parent;
		}
		return parts.join( ' > ' );
	}

	function onPickMove( e ) {
		host.style.pointerEvents = 'none';
		var target = document.elementFromPoint( e.clientX, e.clientY );
		host.style.pointerEvents = '';
		if ( ! target || target === host ) {
			return;
		}
		pickTarget = target;
		var r = target.getBoundingClientRect();
		pickBox.style.cssText = 'left:' + r.left + 'px;top:' + r.top + 'px;width:' + r.width + 'px;height:' + r.height + 'px;';
	}
	function onPickClick( e ) {
		if ( e.composedPath && e.composedPath().indexOf( host ) !== -1 ) {
			return;
		}
		e.preventDefault();
		e.stopPropagation();
		if ( pickTarget ) {
			setElement( {
				selector: cssPath( pickTarget ),
				text: ( pickTarget.innerText || pickTarget.getAttribute( 'alt' ) || pickTarget.getAttribute( 'aria-label' ) || '' ).trim().replace( /\s+/g, ' ' ).slice( 0, 120 )
			} );
		}
		endPick();
	}
	function onPickKey( e ) {
		if ( e.key === 'Escape' ) {
			e.preventDefault();
			endPick();
		}
	}
	function startPick() {
		picking = true;
		closePanel();
		pickBox.hidden = false;
		pickTip.hidden = false;
		document.addEventListener( 'mousemove', onPickMove, true );
		document.addEventListener( 'click', onPickClick, true );
		document.addEventListener( 'keydown', onPickKey, true );
	}
	function endPick() {
		picking = false;
		pickBox.hidden = true;
		pickTip.hidden = true;
		document.removeEventListener( 'mousemove', onPickMove, true );
		document.removeEventListener( 'click', onPickClick, true );
		document.removeEventListener( 'keydown', onPickKey, true );
		openPanel();
	}
	function setElement( info ) {
		state.element = info;
		var old = previews.querySelector( '.fbubble-el' );
		if ( old ) {
			old.remove();
		}
		var rm = el( 'button', { type: 'button', class: 'fbubble-mini fbubble-danger', text: t.remove } );
		var card = el( 'div', { class: 'fbubble-card fbubble-el' }, [
			el( 'p', { class: 'fbubble-hint', text: t.picked } ),
			el( 'code', { text: info.selector } ),
			info.text ? el( 'p', { class: 'fbubble-hint', text: '“' + info.text + '”' } ) : null,
			el( 'div', { class: 'fbubble-mini-row' }, [ rm ] )
		] );
		rm.onclick = function () {
			state.element = null;
			card.remove();
		};
		previews.appendChild( card );
	}

	/* ---------------- Submit ---------------- */
	function envInfo() {
		var tz = '';
		try {
			tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
		} catch ( e ) {}
		return {
			userAgent: navigator.userAgent,
			platform: navigator.platform || '',
			viewport: window.innerWidth + 'x' + window.innerHeight,
			screen: window.screen ? window.screen.width + 'x' + window.screen.height : '',
			dpr: String( window.devicePixelRatio || 1 ),
			language: navigator.language || '',
			timezone: tz,
			referrer: document.referrer || '',
			scroll: Math.round( window.scrollX ) + ',' + Math.round( window.scrollY ),
			console: consoleLog.slice(),
			element: state.element
		};
	}

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		var title = titleIn.value.trim();
		var desc = descIn.value.trim();
		if ( ! title && ! desc ) {
			say( t.needText, true );
			titleIn.focus();
			return;
		}
		if ( emailIn && cfg.guestEmail === 'required' && ! /^\S+@\S+\.\S+$/.test( emailIn.value.trim() ) ) {
			say( t.needEmail, true );
			emailIn.focus();
			return;
		}
		if ( cfg.turnstile && ! captchaToken ) {
			renderCaptcha();
			say( t.captchaWait, true );
			return;
		}
		sendBtn.disabled = true;
		sendBtn.textContent = t.sending;
		say( '' );

		shotBlob().then( function ( blob ) {
			var fd = new FormData();
			var checked = form.querySelector( 'input[name="type"]:checked' );
			fd.append( 'type', checked ? checked.value : '' );
			fd.append( 'title', title );
			fd.append( 'description', desc );
			if ( prioIn ) {
				fd.append( 'priority', prioIn.value );
			}
			if ( nameIn ) {
				fd.append( 'name', nameIn.value.trim() );
			}
			if ( emailIn ) {
				fd.append( 'email', emailIn.value.trim() );
			}
			fd.append( 'website', honey.value );
			fd.append( 'elapsed', String( Math.round( ( Date.now() - formStartedAt ) / 1000 ) ) );
			if ( formStamp ) {
				fd.append( 'form_stamp', formStamp );
			}
			if ( cfg.turnstile ) {
				fd.append( 'captcha_token', captchaToken );
			}
			fd.append( 'page_url', window.location.href );
			fd.append( 'page_title', document.title );
			fd.append( 'env', JSON.stringify( envInfo() ) );
			if ( blob ) {
				fd.append( 'screenshot', blob, 'screenshot.jpg' );
			}
			if ( state.video ) {
				fd.append( 'video', state.video, 'recording.' + ( state.video.type.indexOf( 'mp4' ) !== -1 ? 'mp4' : 'webm' ) );
			}
			return api( '/reports', { method: 'POST', body: fd } );
		} ).then( function ( res ) {
			showThanks( res && res.message );
		} ).catch( function ( err ) {
			say( err.message || t.error, true );
			resetCaptcha();
		} ).then( function () {
			sendBtn.disabled = false;
			sendBtn.textContent = t.send;
		} );
	} );

	var thanks = el( 'div', { class: 'fbubble-thanks', hidden: true } );
	viewNew.appendChild( thanks );

	function resetForm() {
		form.reset();
		previews.innerHTML = '';
		editor = null;
		if ( state.videoUrl ) {
			URL.revokeObjectURL( state.videoUrl );
		}
		state = { shot: null, video: null, videoUrl: '', element: null };
		formStartedAt = Date.now();
		fetchStamp();
		autoShotTaken = false;
		resetCaptcha();
		say( '' );
	}

	function showThanks( text ) {
		resetForm();
		form.hidden = true;
		thanks.innerHTML = '';
		thanks.appendChild( el( 'div', { class: 'fbubble-thanks-ico' }, [ icon( 'check' ) ] ) );
		thanks.appendChild( el( 'p', { text: text || t.thanks } ) );
		var again = el( 'button', { type: 'button', class: 'fbubble-send fbubble-ghost', text: t.another } );
		again.onclick = function () {
			thanks.hidden = true;
			form.hidden = false;
		};
		thanks.appendChild( again );
		thanks.hidden = false;
	}

	/* ------------------------------------------------------------------
	 * My reports
	 * ---------------------------------------------------------------- */
	function loadMine() {
		viewMine.innerHTML = '';
		viewMine.appendChild( el( 'p', { class: 'fbubble-note', text: t.loading } ) );
		api( '/my-reports' ).then( function ( list ) {
			viewMine.innerHTML = '';
			if ( ! list || ! list.length ) {
				viewMine.appendChild( el( 'p', { class: 'fbubble-note', text: t.noReports } ) );
				return;
			}
			list.forEach( function ( r ) {
				viewMine.appendChild( mineItem( r ) );
			} );
		} ).catch( function ( err ) {
			viewMine.innerHTML = '';
			viewMine.appendChild( el( 'p', { class: 'fbubble-msg is-error', text: err.message } ) );
		} );
	}

	function mineItem( r ) {
		var thread = el( 'div', { class: 'fbubble-thread', hidden: true } );
		r.messages.forEach( function ( m ) {
			thread.appendChild( el( 'div', { class: 'fbubble-msgbox fbubble-from-' + m.from }, [
				el( 'strong', { text: m.from === 'you' ? t.you : ( m.name || t.team ) } ),
				el( 'span', { class: 'fbubble-when', text: fmtDate( m.at ) } ),
				el( 'p', { text: m.body } )
			] ) );
		} );
		var replyIn = el( 'textarea', { rows: '2', placeholder: t.replyPh } );
		var replyBtn = el( 'button', { type: 'button', class: 'fbubble-mini', text: t.reply } );
		replyBtn.onclick = function () {
			var body = replyIn.value.trim();
			if ( ! body ) {
				return;
			}
			replyBtn.disabled = true;
			api( '/my-reports/' + r.id + '/reply', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( { message: body } )
			} ).then( function () {
				loadMine();
			} ).catch( function ( err ) {
				replyBtn.disabled = false;
				window.alert( err.message ); // eslint-disable-line no-alert
			} );
		};
		thread.appendChild( el( 'div', { class: 'fbubble-reply' }, [ replyIn, replyBtn ] ) );

		var head = el( 'button', { type: 'button', class: 'fbubble-item-head', 'aria-expanded': 'false' }, [
			el( 'span', { class: 'fbubble-badge fbubble-st-' + r.status, text: r.statusLabel } ),
			el( 'span', { class: 'fbubble-item-title', text: r.title } ),
			el( 'span', { class: 'fbubble-when', text: r.type + ' · ' + fmtDate( r.createdAt ) + ( r.messages.length ? ' · 💬 ' + r.messages.length : '' ) } )
		] );
		head.onclick = function () {
			thread.hidden = ! thread.hidden;
			head.setAttribute( 'aria-expanded', thread.hidden ? 'false' : 'true' );
		};
		return el( 'div', { class: 'fbubble-item' }, [ head, thread ] );
	}

	/* ------------------------------------------------------------------
	 * Mount
	 * ---------------------------------------------------------------- */
	function mount() {
		document.body.appendChild( host );
		placeBubble();
		// Re-place once the stylesheet has sized the bubble.
		setTimeout( placeBubble, 300 );
	}
	if ( document.body ) {
		mount();
	} else {
		document.addEventListener( 'DOMContentLoaded', mount );
	}
}() );

const path = require( 'path' );
const { jest: jestApi } = require( '@jest/globals' );

function setupJQuery() {
	const $ = require( 'jquery' );

	global.jQuery = $;
	global.$ = $;
	window.jQuery = $;
	window.$ = $;

	$.fn.ready = function ( callback ) {
		callback.call( document, $ );
		return this;
	};

	$.fn.fadeOut = function ( _duration, callback ) {
		this.hide();
		if ( typeof callback === 'function' ) {
			callback.call( this[ 0 ] );
		}
		return this;
	};

	$.fn.slideUp = function ( _duration, callback ) {
		this.hide();
		if ( typeof callback === 'function' ) {
			callback.call( this[ 0 ] );
		}
		return this;
	};

	$.fn.slideDown = function ( _duration, callback ) {
		this.show();
		if ( typeof callback === 'function' ) {
			callback.call( this[ 0 ] );
		}
		return this;
	};

	return $;
}

function loadPluginScript( relativePath ) {
	const fullPath = path.resolve( __dirname, '../..', relativePath );

	jestApi.resetModules();
	require( fullPath );
	document.dispatchEvent(
		new Event( 'DOMContentLoaded', { bubbles: true } )
	);
	window.dispatchEvent( new Event( 'load' ) );

	try {
		jestApi.runOnlyPendingTimers();
	} catch {
		// Tests that do not use fake timers do not need an explicit ready flush.
	}
}

function flushPromises() {
	return Promise.resolve().then( () => Promise.resolve() );
}

function createAjaxRequest() {
	const doneCallbacks = [];
	const failCallbacks = [];
	const alwaysCallbacks = [];
	const chain = {
		done( callback ) {
			doneCallbacks.push( callback );
			return chain;
		},
		fail( callback ) {
			failCallbacks.push( callback );
			return chain;
		},
		always( callback ) {
			alwaysCallbacks.push( callback );
			return chain;
		},
	};

	return {
		chain,
		resolve( response ) {
			doneCallbacks.forEach( ( callback ) => callback( response ) );
			alwaysCallbacks.forEach( ( callback ) => callback() );
		},
		reject( xhr ) {
			failCallbacks.forEach( ( callback ) => callback( xhr ) );
			alwaysCallbacks.forEach( ( callback ) => callback() );
		},
	};
}

module.exports = {
	createAjaxRequest,
	flushPromises,
	loadPluginScript,
	setupJQuery,
};

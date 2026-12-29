const path = require( 'path' );
const { jest: jestApi } = require( '@jest/globals' );

function loadPluginScript( relativePath ) {
	const fullPath = path.resolve( __dirname, '../..', relativePath );
	jestApi.resetModules();
	require( fullPath );
}

async function flushPromises() {
	for ( let i = 0; i < 6; i++ ) {
		await Promise.resolve();
	}
}

function createDeferredFetch() {
	let resolveResponse;
	let rejectResponse;

	const fetchMock = jestApi.fn(
		() =>
			new Promise( ( resolve, reject ) => {
				resolveResponse = resolve;
				rejectResponse = reject;
			} )
	);

	global.fetch = fetchMock;

	return {
		fetchMock,
		resolveJson(
			payload,
			{ ok = true, status = 200, statusText = 'OK' } = {}
		) {
			resolveResponse( {
				ok,
				status,
				statusText,
				json: () => Promise.resolve( payload ),
			} );
		},
		rejectNetwork( error ) {
			rejectResponse( error );
		},
	};
}

function cleanupScriptControllers() {
	window.__pwaiAdminController?.abort();
	delete window.__pwaiAdminController;
	window.__pwaiFieldButtonController?.abort();
	delete window.__pwaiFieldButtonController;
}

module.exports = {
	cleanupScriptControllers,
	createDeferredFetch,
	flushPromises,
	loadPluginScript,
};

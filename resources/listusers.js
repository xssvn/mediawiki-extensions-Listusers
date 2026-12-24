const form = document.querySelector( '.listusers-form' );
const results = document.querySelector( '.listusers-results' );
const toggle = form.querySelector( '.listusers-toggle' );
const boxes = [ ...form.querySelectorAll( '[name="group[]"]' ) ];
const controls = '.cdx-table-pager a, th a';
let request;

function getFormState() {
	return new URLSearchParams( new FormData( form ) ).toString();
}

function updateToggle() {
	toggle.textContent = boxes.some( ( box ) => box.checked ) ?
		mw.msg( 'listusers-ext-deselect-all' ) :
		mw.msg( 'listusers-ext-select-all' );
}

async function load( url ) {
	if ( request ) {
		request.abort();
	}
	request = new AbortController();
	const { signal } = request;
	const partial = new URL( url );
	partial.searchParams.set( 'action', 'render' );
	results.setAttribute( 'aria-busy', 'true' );

	let html;
	try {
		const response = await fetch( partial, { signal } );
		if ( !response.ok ) {
			throw new Error( response.status );
		}
		html = await response.text();
	} catch ( e ) {
		if ( !signal.aborted ) {
			location.assign( url );
		}
		return;
	}
	if ( signal.aborted ) {
		return;
	}

	const focused = [ ...results.querySelectorAll( controls ) ].indexOf( document.activeElement );
	results.innerHTML = html;
	results.removeAttribute( 'aria-busy' );
	if ( focused !== -1 ) {
		( results.querySelectorAll( controls )[ focused ] || results ).focus( { preventScroll: true } );
	}
	if ( results.getBoundingClientRect().top < 0 ) {
		results.scrollIntoView();
	}
	mw.hook( 'wikipage.content' ).fire( $( results ) );
}

function navigate( url, replace ) {
	if ( url.href === location.href ) {
		return;
	}
	history[ replace ? 'replaceState' : 'pushState' ]( { listusers: getFormState() }, '', url );
	load( url );
}

function applyFilters( replace ) {
	const url = new URL( mw.util.getUrl( form.elements.title.value ), location );
	const current = new URLSearchParams( location.search );
	for ( const key of [ 'sort', 'asc', 'desc' ] ) {
		if ( current.has( key ) ) {
			url.searchParams.set( key, current.get( key ) );
		}
	}
	if ( !boxes.every( ( box ) => box.checked ) ) {
		boxes.filter( ( box ) => box.checked )
			.forEach( ( box ) => url.searchParams.append( 'group[]', box.value ) );
	}
	for ( const key of [ 'limit', 'username', 'edits' ] ) {
		const { value } = form.elements[ key ];
		if ( value && value !== '0' ) {
			url.searchParams.set( key, value );
		}
	}
	navigate( url, replace );
}

const applySoon = mw.util.debounce( applyFilters, 300 );

toggle.addEventListener( 'click', () => {
	const checked = !boxes.some( ( box ) => box.checked );
	boxes.forEach( ( box ) => {
		box.checked = checked;
	} );
	updateToggle();
	applySoon();
} );
form.addEventListener( 'input', ( e ) => {
	updateToggle();
	applySoon( e.target.name === 'username' );
} );
form.addEventListener( 'submit', ( e ) => {
	e.preventDefault();
	applyFilters();
} );
results.addEventListener( 'click', ( e ) => {
	const link = e.target.closest( controls );
	if ( link && link.href && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey ) {
		e.preventDefault();
		navigate( new URL( link.href ) );
	}
} );
window.addEventListener( 'popstate', ( e ) => {
	if ( !e.state || e.state.listusers === undefined ) {
		return;
	}
	const state = new URLSearchParams( e.state.listusers );
	const groups = state.getAll( 'group[]' );
	boxes.forEach( ( box ) => {
		box.checked = groups.includes( box.value );
	} );
	for ( const key of [ 'limit', 'username', 'edits' ] ) {
		form.elements[ key ].value = state.get( key );
	}
	updateToggle();
	load( new URL( location ) );
} );

history.replaceState( { ...history.state, listusers: getFormState() }, '' );
updateToggle();

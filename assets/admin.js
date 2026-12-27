/* Forms with data-confirm ask first: the same in every Honeill plugin that has no dialog of its own. */
document.addEventListener( 'submit', function ( e ) {
	var question = e.target.getAttribute && e.target.getAttribute( 'data-confirm' );
	if ( question && ! window.confirm( question ) ) {
		e.preventDefault();
	}
} );

/* Forms with data-confirm ask first: the same in every HONeill plugin that has no dialog of its own. "asked" tells the server that it needn't. */
document.addEventListener( 'submit', function ( e ) {
	var question = e.target.getAttribute && e.target.getAttribute( 'data-confirm' );
	if ( question && ! window.confirm( question ) ) {
		e.preventDefault();
	} else if ( question ) {
		e.target.insertAdjacentHTML( 'beforeend', '<input type="hidden" name="asked" value="1">' );
	}
} );

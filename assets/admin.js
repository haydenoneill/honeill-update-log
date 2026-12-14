/* Honeill Update Log: Tools → Honeill Update Log. */
( function () {
	// Forms with data-confirm ask first.
	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		if ( form && form.getAttribute && form.getAttribute( 'data-confirm' ) && ! window.confirm( form.getAttribute( 'data-confirm' ) ) ) {
			e.preventDefault();
		}
	} );

	// Buttons with data-copy copy the field with that id, and say so in the status next to them.
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest && e.target.closest( '[data-copy]' );
		if ( ! button ) {
			return;
		}
		var field = document.getElementById( button.getAttribute( 'data-copy' ) );
		var status = button.parentNode.querySelector( '.honeill-ul-copied' );
		var done = function () {
			if ( status ) {
				status.textContent = window.honeillUl ? window.honeillUl.copied : '';
			}
		};
		if ( navigator.clipboard ) {
			navigator.clipboard.writeText( field.value ).then( done );
		} else {
			field.select();
			document.execCommand( 'copy' );
			done();
		}
	} );
} )();

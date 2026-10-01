( function () {
  'use strict';

  function styleCreationActions() {
    document.querySelectorAll( '.page-title-action, .add-new-h2' ).forEach( function ( action ) {
      if ( action.classList.contains( 'creative-add-action' ) ) {
        return;
      }

      var label = action.textContent.trim();
      if ( ! /^(add|create|new)\b/i.test( label ) ) {
        return;
      }

      var hiddenLabel = document.createElement( 'span' );
      hiddenLabel.className = 'creative-add-action-label';
      while ( action.firstChild ) {
        hiddenLabel.appendChild( action.firstChild );
      }
      action.appendChild( hiddenLabel );
      action.setAttribute( 'aria-label', label );
      action.setAttribute( 'title', label );
      action.classList.add( 'creative-add-action' );
    } );
  }

  if ( document.readyState === 'loading' ) {
    document.addEventListener( 'DOMContentLoaded', styleCreationActions );
  } else {
    styleCreationActions();
  }
} )();

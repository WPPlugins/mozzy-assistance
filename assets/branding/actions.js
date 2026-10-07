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

/* Observe WordPress's detail replacement without altering its navigation or theme state. */
( function () {
  'use strict';
  var observer;
  var cleanupTimer;
  document.addEventListener( 'click', function ( event ) {
    if ( ! document.body.classList.contains( 'mozzy-admin-theme' ) ) return;
    var button = event.target.closest( '.theme-overlay .theme-header .left, .theme-overlay .theme-header .right' );
    if ( ! button || button.disabled || button.classList.contains( 'disabled' ) || button.getAttribute( 'aria-disabled' ) === 'true' ) return;
    if ( window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) return;
    if ( observer ) observer.disconnect();
    window.clearTimeout( cleanupTimer );
    var overlay = button.closest( '.theme-overlay' );
    var container = overlay.parentElement;
    var offset = button.classList.contains( 'right' ) ? 36 : -36;
    observer = new MutationObserver( function () {
      var content = container.querySelector( '.theme-about' );
      if ( ! content ) return;
      observer.disconnect();
      window.clearTimeout( cleanupTimer );
      content.animate( [
        { transform: 'translateX(' + offset + 'px)', opacity: .45 },
        { transform: 'translateX(0)', opacity: 1 }
      ], { duration: 180, easing: 'cubic-bezier(.2,.7,.2,1)' } );
    } );
    observer.observe( container, { childList: true, subtree: true } );
    cleanupTimer = window.setTimeout( function () { observer.disconnect(); }, 1000 );
  }, true );
} )();

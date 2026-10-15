( function () {
  'use strict';

  function initNavigation() {
    var updateSidebarFades = function () {};
    var menuWrap = document.getElementById( 'adminmenuwrap' );
    var menu = document.getElementById( 'adminmenu' );

    // Store cursor coordinates outside the observed menu subtree to avoid
    // triggering menu badge/icon synchronisation on every pointer movement.
    if ( menu && menuWrap ) {
      var hoverFrame = 0;
      var hoverPointer;
      var hoverMotion = window.matchMedia( '(hover: hover) and (pointer: fine) and (prefers-reduced-motion: no-preference)' );
      menu.addEventListener( 'pointermove', function ( event ) {
        if ( ! hoverMotion.matches ) return;
        var link = event.target.closest( 'a.menu-top' );
        if ( ! link || link.parentElement.parentElement !== menu || link.parentElement.matches( '.current, .wp-has-current-submenu' ) ) return;
        hoverPointer = { link: link, x: event.clientX, y: event.clientY };
        if ( hoverFrame ) return;
        hoverFrame = window.requestAnimationFrame( function () {
          hoverFrame = 0;
          if ( ! hoverPointer || ! hoverMotion.matches ) return;
          var rect = hoverPointer.link.getBoundingClientRect();
          menuWrap.style.setProperty( '--geckada-hover-x', ( hoverPointer.x - rect.left ) + 'px' );
          menuWrap.style.setProperty( '--geckada-hover-y', ( hoverPointer.y - rect.top ) + 'px' );
        } );
      } );
      menu.addEventListener( 'pointerleave', function () {
        hoverPointer = null;
        menuWrap.style.removeProperty( '--geckada-hover-x' );
        menuWrap.style.removeProperty( '--geckada-hover-y' );
      } );
    }

    function isCompactMenu() {
      return document.body.classList.contains( 'folded' ) ||
        ( document.body.classList.contains( 'auto-fold' ) &&
          window.matchMedia( '(min-width: 783px) and (max-width: 960px)' ).matches );
    }

    function alignSubmenu( item ) {
      if ( ! isCompactMenu() ) {
        return;
      }

      var submenu = item.querySelector( ':scope > .wp-submenu' );
      if ( ! submenu ) {
        return;
      }

      var parentTop = item.getBoundingClientRect().top;
      var viewportBottom = window.innerHeight - 12;
      var availableHeight = viewportBottom - 64;
      var submenuHeight = Math.min( submenu.scrollHeight, availableHeight );
      var top = Math.max( 64, Math.min( parentTop, viewportBottom - submenuHeight ) );
      submenu.style.setProperty( '--creative-submenu-top', Math.round( top ) + 'px' );
    }

    function measureSubmenu( item ) {
      if ( isCompactMenu() ) {
        return;
      }

      var submenu = item.querySelector( ':scope > .wp-submenu' );
      if ( submenu ) {
        var top = submenu.getBoundingClientRect().top;
        var bottom = Array.from( submenu.children ).reduce( function ( height, child ) {
          return Math.max( height, child.getBoundingClientRect().bottom - top );
        }, submenu.scrollHeight );
        var height = Math.ceil( bottom ) + 'px';
        if ( submenu.style.getPropertyValue( '--creative-submenu-height' ) !== height ) {
          submenu.style.setProperty( '--creative-submenu-height', height );
        }
      }
    }

    function revealSubmenu( item, instant ) {
      if ( ! menuWrap || isCompactMenu() ) {
        return;
      }

      var submenu = item.querySelector( ':scope > .wp-submenu' );
      if ( ! submenu || getComputedStyle( submenu ).display === 'none' ) {
        return;
      }

      var wrapRect = menuWrap.getBoundingClientRect();
      var submenuRect = submenu.getBoundingClientRect();
      var previewBottom = submenuRect.top + Math.min( submenu.scrollHeight, 180 );
      var hidden = previewBottom - ( wrapRect.bottom - 16 );
      if ( hidden > 2 ) {
        menuWrap.scrollTo( {
          top: menuWrap.scrollTop + hidden,
          behavior: instant || window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth'
        } );
      }
    }

    var originalMenuLabels = new WeakMap();

    function syncMenuIconMasks() {
      if ( ! menu || document.body.classList.contains( 'mozzy-icons-wordpress' ) ) return;
      menu.querySelectorAll( '.wp-menu-image' ).forEach( function ( icon ) {
        var image = icon.classList.contains( 'svg' )
          ? icon.style.backgroundImage || window.getComputedStyle( icon ).backgroundImage
          : window.getComputedStyle( icon, '::before' ).backgroundImage;
        if ( ! image || image === 'none' || image.indexOf( 'url(' ) !== 0 ) return;
        // Preserve the source for WordPress SVG painting; the mask uses its alpha shape.
        if ( icon.style.getPropertyValue( '--mozzy-menu-icon-mask' ) !== image ) {
          icon.style.setProperty( '--mozzy-menu-icon-mask', image );
        }
        if ( ! icon.classList.contains( 'mozzy-menu-icon-mask' ) ) {
          icon.classList.add( 'mozzy-menu-icon-mask' );
        }
      } );
    }

    function updateMenuIndicators() {
      syncMenuIconMasks();
      if ( ! menu ) {
        return;
      }

      menu.querySelectorAll( ':scope > li.menu-top' ).forEach( function ( item ) {
        var link = item.querySelector( ':scope > a.menu-top' );
        var name = link && link.querySelector( '.wp-menu-name' );
        if ( ! name ) {
          return;
        }

        var counts = { updates: 0, attention: 0, urgent: 0 };
        item.querySelectorAll( '.update-plugins, .awaiting-mod, .menu-counter' ).forEach( function ( badge ) {
          var countClass = Array.from( badge.classList ).find( function ( className ) {
            return /^count-\d+$/.test( className );
          } );
          var count = countClass ? Number( countClass.slice( 6 ) ) : Number( badge.textContent.replace( /[^0-9]/g, '' ) );
          if ( ! count ) {
            badge.hidden = true;
            badge.setAttribute('aria-hidden', 'true');
            return;
          }

          badge.hidden = false;
          badge.removeAttribute('aria-hidden');
          var type = badge.classList.contains( 'site-health-counter' ) ? 'urgent' :
            badge.classList.contains( 'update-plugins' ) && ! badge.classList.contains( 'wf-menu-badge' ) ? 'updates' : 'attention';
          counts[ type ] = Math.max( counts[ type ], count );
        } );

        var indicator = link.querySelector( ':scope > .creative-menu-indicator' );
        if ( ! counts.updates && ! counts.attention && ! counts.urgent ) {
          if ( indicator ) {
            indicator.remove();
          }
          if ( originalMenuLabels.has( link ) ) {
            var originalLabel = originalMenuLabels.get( link );
            if ( originalLabel === null ) {
              link.removeAttribute( 'aria-label' );
            } else {
              link.setAttribute( 'aria-label', originalLabel );
            }
            originalMenuLabels.delete( link );
          }
          return;
        }

        if ( ! indicator ) {
          indicator = document.createElement( 'span' );
          indicator.setAttribute( 'aria-hidden', 'true' );
          link.appendChild( indicator );
          originalMenuLabels.set( link, link.getAttribute( 'aria-label' ) );
        }
        var indicatorClass = 'creative-menu-indicator' + ( counts.urgent ? ' creative-menu-indicator-urgent' : '' );
        if ( indicator.className !== indicatorClass ) {
          indicator.className = indicatorClass;
        }

        var label = name.cloneNode( true );
        label.querySelectorAll( '.update-plugins, .awaiting-mod, .menu-counter' ).forEach( function ( badge ) {
          badge.remove();
        } );
        var status = [];
        if ( counts.updates ) {
          status.push( counts.updates + ' update' + ( counts.updates === 1 ? '' : 's' ) + ' available' );
        }
        if ( counts.attention ) {
          status.push( counts.attention + ' item' + ( counts.attention === 1 ? ' needs' : 's need' ) + ' attention' );
        }
        if ( counts.urgent ) {
          status.push( counts.urgent + ' site health issue' + ( counts.urgent === 1 ? '' : 's' ) );
        }
        var ariaLabel = label.textContent.trim() + ', ' + status.join( ', ' );
        if ( link.getAttribute( 'aria-label' ) !== ariaLabel ) {
          link.setAttribute( 'aria-label', ariaLabel );
        }
      } );
    }

    updateMenuIndicators();
    if ( menu ) {
      new MutationObserver( updateMenuIndicators ).observe( menu, {
        attributes: true,
        attributeFilter: [ 'class', 'style' ],
        characterData: true,
        childList: true,
        subtree: true
      } );
    }

    document.querySelectorAll( '#adminmenu > li.menu-top' ).forEach( function ( item ) {
      if ( ! item.querySelector( ':scope > .wp-submenu' ) ) {
        return;
      }

      measureSubmenu( item );
      // Font loading and wrapped labels can change link heights after startup.
      if ( window.ResizeObserver ) {
        var submenuObserver = new ResizeObserver( function () { measureSubmenu( item ); } );
        Array.from( item.querySelector( ':scope > .wp-submenu' ).children ).forEach( function ( child ) {
          submenuObserver.observe( child );
        } );
      }
      item.querySelector( ':scope > .wp-submenu' ).addEventListener( 'transitionend', function ( event ) {
        if ( event.propertyName === 'max-height' ) {
          updateSidebarFades();
        }
      } );

      var timer;
      var closeTimer;

      function scheduleOpen() {
        window.clearTimeout( timer );
        alignSubmenu( item );
        timer = window.setTimeout( function () {
          item.classList.add( 'creative-hover-ready' );
          alignSubmenu( item );
          measureSubmenu( item );
          updateSidebarFades();
          window.requestAnimationFrame( function () { revealSubmenu( item, false ); } );
        }, 900 );
      }

      item.addEventListener( 'mouseenter', function () {
        window.clearTimeout( closeTimer );
        scheduleOpen();
      } );

      function scheduleClose() {
        window.clearTimeout( timer );
        window.clearTimeout( closeTimer );
        closeTimer = window.setTimeout( function () {
          if ( ! item.matches( ':hover' ) && ! item.contains( document.activeElement ) ) {
            item.classList.remove( 'creative-hover-ready' );
            updateSidebarFades();
          }
        }, 250 );
      }

      item.addEventListener( 'mouseleave', scheduleClose );
      item.addEventListener( 'focusout', scheduleClose );

      item.addEventListener( 'focusin', function () {
        window.clearTimeout( closeTimer );
        alignSubmenu( item );
        measureSubmenu( item );
        window.requestAnimationFrame( function () { revealSubmenu( item, false ); } );
      } );

      if ( item.matches( ':hover' ) ) {
        scheduleOpen();
      }
    } );

    var collapseItem = document.getElementById( 'collapse-menu' );
    if ( menu && collapseItem ) {
      menu.appendChild( collapseItem );
    }

    if ( menuWrap && menu ) {
      updateSidebarFades = function () {
        var canScroll = menuWrap.scrollHeight > menuWrap.clientHeight + 2;
        document.body.classList.toggle( 'creative-sidebar-can-scroll-up', canScroll && menuWrap.scrollTop > 2 );
        document.body.classList.toggle(
          'creative-sidebar-can-scroll-down',
          canScroll && menuWrap.scrollTop + menuWrap.clientHeight < menuWrap.scrollHeight - 2
        );
      };

      menuWrap.addEventListener( 'scroll', function () {
        menu.querySelectorAll( 'li.creative-hover-ready, li:focus-within' ).forEach( alignSubmenu );
        updateSidebarFades();
      }, { passive: true } );

      window.addEventListener( 'resize', function () {
        menu.querySelectorAll( 'li.menu-top' ).forEach( measureSubmenu );
        menu.querySelectorAll( 'li.creative-hover-ready, li:focus-within' ).forEach( alignSubmenu );
        updateSidebarFades();
      } );

      menuWrap.addEventListener( 'transitionend', function ( event ) {
        if ( event.propertyName === 'width' ) {
          updateSidebarFades();
        }
      } );

      updateSidebarFades();

      var currentItem = menu.querySelector( 'li.wp-has-current-submenu' );
      if ( currentItem ) {
        window.requestAnimationFrame( function () { revealSubmenu( currentItem, true ); } );
      }
    }

    var collapseButton = document.getElementById( 'collapse-button' );
    if ( collapseButton ) {
      collapseButton.addEventListener( 'click', function () {
        if ( ! menuWrap || ! menu ) {
          return;
        }

        var wrapRect = menuWrap.getBoundingClientRect();
        var links = Array.from( menu.querySelectorAll( ':scope > li.menu-top > a.menu-top' ) );
        var current = menu.querySelector( 'li.wp-has-current-submenu > a.menu-top' );
        var isVisible = function ( link ) {
          var rect = link.getBoundingClientRect();
          return rect.bottom > wrapRect.top + 4 && rect.top < wrapRect.bottom - 4;
        };
        var anchor = current && isVisible( current ) ? current :
          links.find( function ( link ) {
            var rect = link.getBoundingClientRect();
            return rect.top >= wrapRect.top + 4 && rect.bottom <= wrapRect.bottom - 4;
          } ) || links.find( isVisible );

        if ( ! anchor ) {
          return;
        }

        var targetTop = Math.max( wrapRect.top + 8, anchor.getBoundingClientRect().top );
        function restoreAnchor() {
          menuWrap.scrollTop += anchor.getBoundingClientRect().top - targetTop;
          updateSidebarFades();
        }

        window.requestAnimationFrame( restoreAnchor );
        function finish( event ) {
          if ( event.target !== menuWrap || event.propertyName !== 'width' ) {
            return;
          }
          menuWrap.removeEventListener( 'transitionend', finish );
          restoreAnchor();
          menu.querySelectorAll( 'li.menu-top' ).forEach( measureSubmenu );
          var active = menu.querySelector( 'li.wp-has-current-submenu' );
          if ( active ) {
            revealSubmenu( active, false );
          }
        }
        menuWrap.addEventListener( 'transitionend', finish );
        window.setTimeout( function () { menuWrap.removeEventListener( 'transitionend', finish ); }, 400 );
      }, true );

      function updateCollapseTooltip() {
        var labelText = collapseButton.getAttribute( 'aria-expanded' ) === 'false' ? 'Expand Menu' : 'Collapse Menu';
        if ( window.wp && window.wp.i18n ) {
          labelText = window.wp.i18n.__( labelText, 'mozzy-assistance' );
        }
        var label = collapseButton.querySelector( '.collapse-button-label' );
        if ( label ) {
          label.textContent = labelText;
        }
        collapseButton.title = labelText;
      }

      updateCollapseTooltip();
      new MutationObserver( updateCollapseTooltip ).observe( collapseButton, {
        attributes: true,
        attributeFilter: [ 'aria-label', 'aria-expanded' ]
      } );
    }
  }

  if ( document.readyState === 'loading' ) {
    document.addEventListener( 'DOMContentLoaded', initNavigation );
  } else {
    initNavigation();
  }
} )();

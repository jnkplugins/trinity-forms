// Trinity Forms admin scripts
( function () {
    "use strict";

    // Settings: a row of jump links built from the section headings, so a long
    // settings page (payments, AI, spam, licence) is one click from any section.
    // Pure progressive enhancement: without it the page reads top to bottom.
    function buildJumpLinks() {
        var nav = document.querySelector( ".jnkui .tf-jump" );
        if ( ! nav ) {
            return;
        }
        if ( buildSettingsLayout( nav ) ) {
            return;
        }
        var heads = document.querySelectorAll( ".jnkui .tf-settings > h2, .jnkui #tf-licence" );
        if ( heads.length < 3 ) {
            return;
        }
        heads.forEach( function ( h, i ) {
            if ( ! h.id ) {
                h.id = "tf-section-" + ( i + 1 );
            }
            var a = document.createElement( "a" );
            a.href = "#" + h.id;
            a.textContent = h.textContent.trim();
            nav.appendChild( a );
        } );
        nav.hidden = false;
    }

    /*
     * Settings (2.30.0): a menu of sections on the left and one section on screen,
     * instead of a 7,000px page. Sections are tagged data-tf-section in PHP (core
     * and Pro); everything after a tagged heading up to the next one belongs to it.
     * Nothing leaves the settings <form>: hidden sections are display:none, so
     * every field is still sent on Save, under the same names as before.
     */
    function buildSettingsLayout( jump ) {
        var cfg  = ( window.TrinityFormsAdmin || {} ).settings;
        var form = document.querySelector( ".jnkui form.tf-settings" );
        var page = form && form.parentNode;
        if ( ! cfg || ! form || ! page.querySelector( "[data-tf-section]" ) ) {
            return false;
        }
        var i18n = cfg.i18n || {}, sections = cfg.sections || {}, groups = cfg.groups || {};
        var extra = 0;

        // 1. Inside the form: wrap each tagged heading and what follows it.
        var current = null;
        Array.prototype.slice.call( form.children ).forEach( function ( el ) {
            var slug = el.getAttribute( "data-tf-section" );
            if ( ! slug && /^H2$/.test( el.tagName ) ) {
                slug = "x" + ( ++extra );
                el.setAttribute( "data-tf-section", slug );
            }
            if ( slug ) {
                current = document.createElement( "div" );
                current.className = "tf-sec";
                current.setAttribute( "data-tf-panel", slug );
                form.insertBefore( current, el );
            }
            var keep = el.matches( "input[type=hidden], .tf-default-submit, .tf-sticky-save" );
            if ( current && ! keep && el !== current ) {
                current.appendChild( el );
            }
        } );
        // 2. Outside it: cards with their own forms (Email check, PDF fonts, IPs) and the licence.
        Array.prototype.slice.call( page.children ).forEach( function ( el ) {
            if ( el.hasAttribute( "data-tf-section" ) ) {
                el.classList.add( "tf-sec" );
                el.setAttribute( "data-tf-panel", el.getAttribute( "data-tf-section" ) );
            }
        } );

        // 3. Layout: menu + main column, starting at the first section.
        var all   = Array.prototype.slice.call( page.querySelectorAll( ".tf-sec" ) );
        var start = Array.prototype.slice.call( page.children ).filter( function ( el ) {
            return el === form || el.classList.contains( "tf-sec" );
        } )[0];
        var layout = document.createElement( "div" );
        layout.className = "tf-set-layout";
        var menu = document.createElement( "nav" );
        menu.className = "tf-set-nav";
        menu.setAttribute( "aria-label", jump.getAttribute( "aria-label" ) || "" );
        var main = document.createElement( "div" );
        main.className = "tf-set-main";
        page.insertBefore( layout, start );
        layout.appendChild( menu );
        layout.appendChild( main );
        var node = layout.nextSibling;
        while ( node ) {
            var next = node.nextSibling;
            main.appendChild( node );
            node = next;
        }
        jump.parentNode.removeChild( jump );

        // 4. The menu, in the order PHP gives, then anything untagged under More.
        var present = [];
        all.forEach( function ( el ) {
            var s = el.getAttribute( "data-tf-panel" );
            if ( present.indexOf( s ) === -1 ) present.push( s );
        } );
        var order = Object.keys( sections );
        present.sort( function ( a, b ) {
            var ia = order.indexOf( a ), ib = order.indexOf( b );
            return ( ia === -1 ? 999 : ia ) - ( ib === -1 ? 999 : ib );
        } );
        var search = document.createElement( "input" );
        search.type = "search";
        search.className = "tf-set-find";
        search.placeholder = i18n.find || "Find a setting…";
        search.setAttribute( "aria-label", i18n.find || "Find a setting" );
        menu.appendChild( search );
        var links = {}, heads = {};
        var lastGroup = null;
        present.forEach( function ( s ) {
            var meta  = sections[ s ];
            var group = meta ? meta[1] : "more";
            if ( group !== lastGroup ) {
                var g = document.createElement( "div" );
                g.className = "tf-set-group";
                g.textContent = groups[ group ] || group;
                g.setAttribute( "data-group", group );
                menu.appendChild( g );
                heads[ group ] = g;
                lastGroup = group;
            }
            var first = page.querySelector( '.tf-sec[data-tf-panel="' + s + '"]' );
            var title = first && first.querySelector( "h2, h3" );
            var a = document.createElement( "a" );
            a.href = "#" + s;
            a.textContent = meta ? meta[0] : ( title ? title.textContent.trim() : s );
            a.setAttribute( "data-panel", s );
            a.setAttribute( "data-group", group );
            menu.appendChild( a );
            links[ s ] = a;
        } );
        var empty = document.createElement( "p" );
        empty.className = "tf-set-empty";
        empty.textContent = i18n.noMatch || "No setting matches.";
        empty.hidden = true;
        menu.appendChild( empty );

        var save = form.querySelector( ".tf-sticky-save" );
        var key  = "tfSettingsSection";
        function show( s, focus ) {
            if ( ! links[ s ] ) s = present[0];
            all.forEach( function ( el ) { el.hidden = el.getAttribute( "data-tf-panel" ) !== s; } );
            Object.keys( links ).forEach( function ( k ) {
                links[ k ].classList.toggle( "is-active", k === s );
                if ( k === s ) links[ k ].setAttribute( "aria-current", "true" ); else links[ k ].removeAttribute( "aria-current" );
            } );
            // Save belongs to the settings form; sections that are only cards
            // with their own buttons (Email check, PDF fonts) have nothing to save.
            if ( save ) save.hidden = ! form.querySelector( '.tf-sec[data-tf-panel="' + s + '"]' );
            try { window.sessionStorage.setItem( key, s ); } catch ( e ) {}
            if ( window.history && window.history.replaceState ) window.history.replaceState( null, "", "#" + s );
            if ( focus ) {
                var h = main.querySelector( '.tf-sec[data-tf-panel="' + s + '"] h2, .tf-sec[data-tf-panel="' + s + '"] h3' );
                if ( h ) { h.setAttribute( "tabindex", "-1" ); h.focus( { preventScroll: true } ); }
                layout.scrollIntoView( { block: "start" } );
            }
        }
        menu.addEventListener( "click", function ( e ) {
            var a = e.target.closest( "a[data-panel]" );
            if ( ! a ) return;
            e.preventDefault();
            show( a.getAttribute( "data-panel" ), true );
        } );
        // A link to an old anchor (#tf-paypal, #tf-licence, #tf-spam-rules) or a section name.
        function fromHash() {
            var h = decodeURIComponent( ( window.location.hash || "" ).slice( 1 ) );
            if ( ! h ) return null;
            if ( links[ h ] ) return h;
            var el = document.getElementById( h );
            var sec = el && el.closest( ".tf-sec" );
            return sec ? sec.getAttribute( "data-tf-panel" ) : null;
        }
        window.addEventListener( "hashchange", function () { var s = fromHash(); if ( s ) show( s, true ); } );
        var saved = null;
        try { saved = window.sessionStorage.getItem( key ); } catch ( e ) {}
        show( fromHash() || saved || present[0], false );

        // 5. Find a setting: keep the sections whose text matches.
        search.addEventListener( "input", function () {
            var q = search.value.trim().toLowerCase(), any = false;
            var seen = {};
            present.forEach( function ( s ) {
                var text = "";
                page.querySelectorAll( '.tf-sec[data-tf-panel="' + s + '"]' ).forEach( function ( el ) { text += " " + el.textContent; } );
                text += " " + links[ s ].textContent;
                var hit = ! q || text.toLowerCase().indexOf( q ) !== -1;
                links[ s ].hidden = ! hit;
                if ( hit ) { any = true; seen[ links[ s ].getAttribute( "data-group" ) ] = true; }
            } );
            Object.keys( heads ).forEach( function ( g ) { heads[ g ].hidden = ! seen[ g ]; } );
            empty.hidden = any;
        } );
        search.addEventListener( "keydown", function ( e ) {
            if ( e.key !== "Enter" ) return;
            e.preventDefault();
            var first = menu.querySelector( "a[data-panel]:not([hidden])" );
            if ( first ) show( first.getAttribute( "data-panel" ), true );
        } );

        // 6. Unsaved changes: say so by the Save button, and before leaving.
        if ( save ) {
            var flag = document.createElement( "span" );
            flag.className = "tf-set-dirty";
            flag.textContent = i18n.unsaved || "Unsaved changes";
            flag.hidden = true;
            save.insertBefore( flag, save.firstChild );
            var dirty = false;
            var mark = function ( e ) {
                if ( e.target && e.target.closest && e.target.closest( ".tf-set-find" ) ) return;
                dirty = true;
                flag.hidden = false;
            };
            form.addEventListener( "input", mark );
            form.addEventListener( "change", mark );
            form.addEventListener( "submit", function () { dirty = false; } );
            window.addEventListener( "beforeunload", function ( e ) {
                if ( ! dirty ) return;
                e.preventDefault();
                e.returnValue = i18n.leave || "";
            } );
        }
        document.body.classList.add( "tf-settings-sections" );
        return true;
    }

    // Close an open "More" tab menu when clicking anywhere else.
    document.addEventListener( "click", function ( e ) {
        document.querySelectorAll( ".jnkui .jnkui-more[open]" ).forEach( function ( d ) {
            if ( ! d.contains( e.target ) ) {
                d.removeAttribute( "open" );
            }
        } );
    } );

    // Phones: the section tabs scroll sideways, and the current one could sit
    // off the right edge (Import / Export, Integrations). Bring it into view.
    // Only the tab row scrolls; the page itself stays where it is.
    function showActiveTab() {
        var row = document.querySelector( ".jnkui .jnkui-tabs" );
        if ( ! row || row.scrollWidth <= row.clientWidth ) {
            return;
        }
        var tab = row.querySelector( ":scope > .jnkui-tab.is-active, :scope > .jnkui-more > summary.is-active" );
        if ( ! tab ) {
            return;
        }
        var r = row.getBoundingClientRect();
        var t = tab.getBoundingClientRect();
        if ( t.left < r.left || t.right > r.right ) {
            // Centre it; scrollLeft clamps itself, in either writing direction.
            row.scrollLeft += ( t.left + t.width / 2 ) - ( r.left + r.width / 2 );
        }
    }

    function ready() {
        buildJumpLinks();
        showActiveTab();
    }

    if ( document.readyState === "loading" ) {
        document.addEventListener( "DOMContentLoaded", ready );
    } else {
        ready();
    }
} )();

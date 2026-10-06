const { getAutoRevealStatus } = require( './ipRevealUtils.js' );

/**
 * Update the IP auto-reveal tool link label across skins (T408534)
 *
 * @param {jQuery} $toolLinks Tool link items
 * @param {mw.Message} message Message to show
 */
function setToolLinkText( $toolLinks, message ) {
	const text = message.text();
	$toolLinks.each( function () {
		const $toolLink = $( this );
		const $label = $toolLink.find( 'span' ).filter( function () {
			return this.children.length === 0 && this.textContent.trim() !== '';
		} ).last();

		if ( $label.length ) {
			$label.text( text );
			return;
		}

		const $link = $toolLink.is( 'a' ) ? $toolLink : $toolLink.find( 'a' ).first();
		if ( !$link.length ) {
			$toolLink.text( text );
			return;
		}

		const textNode = $link.contents().filter( function () {
			return this.nodeType === 3 && this.nodeValue.trim() !== '';
		} ).get( 0 );

		if ( textNode ) {
			textNode.nodeValue = text;
		} else {
			$link.append( document.createTextNode( text ) );
		}
	} );
}

/**
 * Run code when the page loads.
 *
 * @param {string|*} documentRoot A Document or selector to use as the root of the
 *   search for elements
 */
module.exports = function ( documentRoot ) {
	if ( !documentRoot ) {
		documentRoot = document;
	}

	const $toolLinks = $( '#t-checkuser-ip-auto-reveal, .checkuser-ip-auto-reveal', documentRoot );
	const updateToolLinkText = ( message ) => setToolLinkText( $toolLinks, message );

	// Ensure the IP auto-reveal toollink has the correct message, even if the UI is cached
	getAutoRevealStatus().then( ( expiry ) => {
		if ( expiry ) {
			updateToolLinkText( mw.message( 'checkuser-ip-auto-reveal-link-sidebar-on' ) );
		} else {
			updateToolLinkText( mw.message( 'checkuser-ip-auto-reveal-link-sidebar' ) );
		}
	} );

	$( '.checkuser-ip-auto-reveal', documentRoot ).on(
		'click',
		( event ) => {
			event.preventDefault();
			mw.loader.using( [ 'vue', '@wikimedia/codex' ] ).then( () => {
				getAutoRevealStatus( true ).then( ( expiry ) => {
					$( 'body' ).append(
						$( '<div>' ).attr( { id: 'checkuser-ip-auto-reveal' } )
					);
					let App;
					if ( expiry ) {
						App = require( './components/IPAutoRevealOffDialog.vue' );
					} else {
						App = require( './components/IPAutoRevealOnDialog.vue' );
					}
					const Vue = require( 'vue' );
					Vue.createMwApp( App, {
						expiryTimestamp: Number( expiry ),
						setToolLinkText: updateToolLinkText
					} ).mount( '#checkuser-ip-auto-reveal' );
				}, () => {
					// Without the current status, neither dialog can be shown correctly
					mw.notify( mw.message( 'checkuser-ip-auto-reveal-error-status' ), {
						type: 'error'
					} );
				} );
			} );
		} );
};

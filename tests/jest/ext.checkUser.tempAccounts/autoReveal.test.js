'use strict';

jest.mock( '../../../modules/ext.checkUser.tempAccounts/ipRevealUtils.js', () => ( {
	getAutoRevealStatus: jest.fn()
} ) );
jest.mock( 'vue', () => ( {
	...jest.requireActual( 'vue' ),
	createMwApp: jest.fn()
} ) );
jest.mock( '../../../modules/ext.checkUser.tempAccounts/components/IPAutoRevealOnDialog.vue', () => ( {} ) );

const jquery = require( 'jquery' );
const { flushPromises } = require( '@vue/test-utils' );
const { createMwApp } = require( 'vue' );
const { getAutoRevealStatus } = require( '../../../modules/ext.checkUser.tempAccounts/ipRevealUtils.js' );
const initAutoReveal = require( '../../../modules/ext.checkUser.tempAccounts/autoReveal.js' );

const offMessage = 'checkuser-ip-auto-reveal-link-sidebar';
const onMessage = 'checkuser-ip-auto-reveal-link-sidebar-on';

describe( 'IP auto-reveal tool link', () => {
	beforeAll( () => {
		global.$ = jquery;
	} );

	afterEach( () => {
		document.body.replaceChildren();
		jest.restoreAllMocks();
	} );

	it( 'updates a label span only within the given root', async () => {
		document.body.innerHTML = `
			<a class="checkuser-ip-auto-reveal">Outside</a>
			<ul id="menu">
				<li id="t-checkuser-ip-auto-reveal">
					<a><span class="icon"></span><span class="label">Stale</span></a>
				</li>
			</ul>
		`;
		const icon = document.querySelector( '.icon' );
		getAutoRevealStatus.mockResolvedValue( 123 );

		initAutoReveal( '#menu' );
		await flushPromises();

		expect( document.querySelector( '.label' ).textContent ).toBe( mw.message( onMessage ).text() );
		expect( document.querySelector( '.icon' ) ).toBe( icon );
		expect( document.querySelector( '.checkuser-ip-auto-reveal' ).textContent ).toBe( 'Outside' );
	} );

	it( 'lets the dialog update plain-text menu labels without reloading', async () => {
		document.body.innerHTML = `
			<ul>
				<li id="t-checkuser-ip-auto-reveal"><a href="#">Stale</a></li>
			</ul>
			<a class="checkuser-ip-auto-reveal" href="#"><span class="icon"></span>Stale</a>
		`;
		const menuItemLink = document.querySelector( '#t-checkuser-ip-auto-reveal a' );
		const linkWithIcon = document.querySelector( '.checkuser-ip-auto-reveal' );
		const icon = linkWithIcon.querySelector( '.icon' );
		getAutoRevealStatus.mockResolvedValue( null );
		jest.spyOn( mw.loader, 'using' ).mockResolvedValue();
		createMwApp.mockReturnValue( { mount: jest.fn() } );

		initAutoReveal();
		await flushPromises();
		expect( linkWithIcon.textContent ).toBe( mw.message( offMessage ).text() );

		linkWithIcon.click();
		await flushPromises();
		const [ , props ] = createMwApp.mock.calls[ 0 ];
		props.setToolLinkText( mw.message( onMessage ) );

		expect( menuItemLink.textContent ).toBe( mw.message( onMessage ).text() );
		expect( linkWithIcon.textContent ).toBe( mw.message( onMessage ).text() );
		expect( linkWithIcon.querySelector( '.icon' ) ).toBe( icon );
	} );
} );

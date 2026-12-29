// What a site owner does with HONeill Update Log, from its readme: change how long entries are kept, see what the
// plugin itself has been doing, export the log, and save a webhook address. This file is this plugin's own; the
// other specs are shared. It runs before them, so the screens they check have entries on them.
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { test, expect, dir, url, wp, signIn } = require( '../support/site' );

const screen = '/wp-admin/tools.php?page=honeill-update-log';

/** Puts a one-file plugin with this header in the test site and activates it: a change for the log to record. */
function activate( file, header ) {
	fs.writeFileSync( path.join( dir, 'site/wp-content/plugins', file + '.php' ), `<?php\n/*\n${ header }\n*/\n` );
	wp( 'plugin', 'activate', file );
}

test.beforeEach( async ( { page } ) => {
	await signIn( page, 'administrator' );
} );

test( 'the Settings tab is saved as a whole, and a mistyped email address is named beside its field', async ( { page } ) => {
	await page.goto( screen + '&tab=settings' );
	await page.fill( '#honeill-ul-days', '90' );
	await page.fill( '#honeill-ul-rows', '700' );
	await page.fill( '#honeill-ul-emails', 'bob at example, jane@example.test' );
	await page.check( 'input[name="weekly"]' );
	await page.click( '#honeill-ul-settings-save' );
	// The browser stops the form here, so nothing typed is lost.
	expect( await page.locator( '#honeill-ul-emails' ).evaluate( ( field ) => field.validity.valid ) ).toBe( false );
	await expect( page.locator( '#honeill-ul-days' ) ).toHaveValue( '90' );

	// Good enough for a browser, not for WordPress: a domain without a dot.
	await page.fill( '#honeill-ul-emails', 'bob@example, jane@example.test' );
	await page.click( '#honeill-ul-settings-save' );
	await expect( page.locator( '.notice-error' ) ).toContainText( 'Not everything under "Email to" is an email address' );
	await expect( page.locator( '#honeill-ul-emails' ) ).toHaveAccessibleDescription( /^Not an email address, so nothing is sent to it: bob@example / );
	await expect( page.locator( '#honeill-ul-emails' ) ).toHaveValue( /bob@example, ?jane@example\.test/ );

	await page.fill( '#honeill-ul-emails', 'jane@example.test' );
	await page.click( '#honeill-ul-settings-save' );
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );

	await page.goto( screen + '&tab=settings' );
	await expect( page.locator( '#honeill-ul-days' ) ).toHaveValue( '90' );
	await expect( page.locator( '#honeill-ul-rows' ) ).toHaveValue( '700' );
	await expect( page.locator( '#honeill-ul-emails' ) ).toHaveValue( 'jane@example.test' );
	await expect( page.locator( 'input[name="weekly"]' ) ).toBeChecked();
	await page.uncheck( 'input[name="weekly"]' );
	await page.click( '#honeill-ul-settings-save' );
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
} );

test( 'with everything recorded, a change shows up under Diagnostics', async ( { page } ) => {
	await page.goto( screen + '&tab=diagnostics' );
	await page.selectOption( '#honeill-ul-log-level', { label: 'Everything (debug, switches off after 24 hours)' } );
	await page.click( '#honeill-ul-log-save' );
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Logging level saved.' );
	await expect( page.locator( '#honeill-ul-log-level' ) ).toHaveValue( '4' );

	activate( 'e2e-recorded', 'Plugin Name: E2E Recorded\nVersion: 1.0' );

	await page.goto( screen + '&tab=diagnostics' );
	await expect( page.locator( 'table.widefat tbody tr' ).first() ).toContainText( 'Change recorded.' );
	await expect( page.locator( '#honeill-ul-log-export' ) ).toHaveValue( /\n.+ DEBUG {2}logged {2}Change recorded\./ );
} );

test( 'the CSV export downloads as a file, and a name that is a spreadsheet formula is made harmless', async ( { page } ) => {
	// A plugin whose name and version are formulas. Activating it is logged with both, as any plugin's would be.
	activate( 'e2e-formula', 'Plugin Name: =HYPERLINK("https://example.test","Update")\nVersion: +1.0' );

	await page.goto( screen );
	await expect( page.locator( '.honeill-ul-table' ) ).toContainText( '=HYPERLINK("https://example.test","Update")' );

	const [ download, response ] = await Promise.all( [
		page.waitForEvent( 'download' ),
		page.waitForResponse( ( answer ) => answer.url().includes( '/wp-admin/admin-post.php' ) ),
		page.click( '#honeill-ul-export' ),
	] );
	expect( response.headers()[ 'content-type' ] ).toBe( 'text/csv; charset=utf-8' );
	expect( response.headers()[ 'content-disposition' ] ).toMatch( /^attachment; filename=honeill-update-log-\d{8}-\d{6}\.csv$/ );
	expect( response.headers()[ 'cache-control' ] ).toContain( 'no-store' );

	const rows = fs.readFileSync( await download.path(), 'utf8' ).trim().split( '\n' );
	expect( rows[ 0 ] ).toBe( '"Logged at (UTC)",Event,Type,Item,"File or folder",From,To,Success,By' );
	const row = rows.find( ( line ) => line.includes( 'HYPERLINK' ) );
	expect( row ).toContain( `,"'=HYPERLINK(""https://example.test"",""Update"")",` );
	expect( row ).toContain( `,'+1.0,` );
	// No cell anywhere in the file may start with a character a spreadsheet reads as a formula.
	expect( rows.filter( ( line ) => /(^|,)"?[=+\-@\t\r]/.test( line ) ) ).toEqual( [] );
} );

test( 'on the command line, a value that is not one is refused, instead of listing everything', () => {
	expect( () => wp( 'honeill-update-log', 'list', '--event=nonsense' ) ).toThrow( /Not a value --event takes: nonsense/ );
	expect( () => wp( 'honeill-update-log', 'list', '--from=26/12/2026' ) ).toThrow( /Not a value --from takes/ );
} );

test( 'a saved webhook address is never shown again, an address on a private network is refused, and it can be removed', async ( { page } ) => {
	// 192.0.2.1 is reserved for documentation, so it is nobody's (test-site.php lets the test site accept it);
	// alerts stay off, so nothing is sent to it. The screen hints at a saved address with its last four
	// characters, which is why the secret is not last.
	const secret = 'e2e-secret-4f7a91';
	const webhook = `https://192.0.2.1/services/${ secret }/hook`;

	await page.goto( screen + '&tab=settings' );
	await page.fill( '#honeill-ul-webhook', webhook );
	await page.click( '#honeill-ul-settings-save' );
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
	expect( wp( 'option', 'get', 'honeill_ul_notify_webhook' ) ).toBe( webhook );

	expect( wp( 'eval', "echo Honeill_UL_Notifications::clean_webhook('//192.0.2.1/hook');" ), 'an address without https:' ).toBe( '' );

	// A webhook is fetched by the server, so one that points inside the site's own network must not be kept.
	await page.fill( '#honeill-ul-webhook', 'https://192.168.0.10/hook' );
	await page.click( '#honeill-ul-settings-save' );
	await expect( page.locator( '.notice-error' ) ).toContainText( 'That webhook address wasn\'t saved' );
	expect( wp( 'option', 'get', 'honeill_ul_notify_webhook' ) ).toBe( webhook );

	for ( const tab of [ '&tab=settings', '&tab=diagnostics', '&tab=help', '' ] ) {
		await page.goto( screen + tab );
		expect( await page.content(), 'the page at ' + ( tab || 'the Log tab' ) ).not.toContain( secret );
	}

	await page.goto( screen + '&tab=settings' );
	await expect( page.locator( '#honeill-ul-webhook' ) ).toHaveValue( '' );
	await page.check( 'input[name="webhook_remove"]' );
	await page.click( '#honeill-ul-settings-save' );
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
	expect( wp( 'option', 'get', 'honeill_ul_notify_webhook' ) ).toBe( '' );
	await expect( page.locator( 'input[name="webhook_remove"]' ) ).toHaveCount( 0 );

	// The message has left the address, so a refresh doesn't say it again.
	await page.reload();
	await expect( page.locator( '#honeill-ul-webhook' ) ).toBeVisible();
	await expect( page.locator( '.notice-success' ) ).toHaveCount( 0 );
} );

test( 'without the page\'s script, clearing the log asks on a page of its own', async ( { browser } ) => {
	const page = await browser.newPage( { baseURL: url, javaScriptEnabled: false } );
	await signIn( page, 'administrator' );
	activate( 'e2e-asked', 'Plugin Name: E2E Asked\nVersion: 1.0' );
	for ( const answer of [ 'Cancel', 'Yes, go ahead' ] ) {
		await page.goto( screen );
		await expect( page.locator( '.honeill-ul-table' ) ).toContainText( 'E2E Asked' );
		await page.click( '#honeill-ul-clear' );
		await expect( page.locator( 'body' ) ).toContainText( 'Clear the whole log? This cannot be undone.' );
		await page.getByText( answer, { exact: true } ).click();
	}
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Log cleared.' );
	await expect( page.locator( '.honeill-ul-table tbody tr' ) ).toHaveCount( 1 );
	await page.close();
} );

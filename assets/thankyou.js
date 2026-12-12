( function () {
	const cfg = window.budgiepayOrder;
	const status = document.querySelector( '.budgiepay-status' );
	if ( ! cfg || ! status ) return;
	let tries = 0;
	async function check() {
		tries += 1;
		try {
			const res = await fetch( cfg.url, { credentials: 'same-origin' } );
			const body = await res.json();
			if ( body.paid || body.status === 'cancelled' || body.status === 'on-hold' ) {
				window.location.reload();
				return;
			}
			if ( body.payment_status === 'confirming' ) status.textContent = cfg.confirming;
		} catch ( e ) {
			// Try again on the next tick.
		}
		// Every 10 s for the first 30 minutes, then every minute.
		setTimeout( check, tries < 180 ? 10000 : 60000 );
	}
	setTimeout( check, 5000 );
} )();

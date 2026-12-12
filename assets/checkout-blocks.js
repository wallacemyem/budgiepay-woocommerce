( function () {
	const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
	const { getSetting } = window.wc.wcSettings;
	const { createElement: h, useState, useEffect } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;

	const data = getSetting( 'budgiepay_data', {} );
	const title = decodeEntities( data.title || 'Pay with USDT or USDC' );
	const assets = data.assets || [];

	function Content( { eventRegistration, emitResponse } ) {
		const [ asset, setAsset ] = useState( assets.length ? assets[ 0 ].value : '' );
		const { onPaymentSetup } = eventRegistration;
		useEffect(
			() =>
				onPaymentSetup( () => ( {
					type: emitResponse.responseTypes.SUCCESS,
					meta: { paymentMethodData: { budgiepay_asset: asset } },
				} ) ),
			[ onPaymentSetup, asset, emitResponse.responseTypes.SUCCESS ]
		);
		return h(
			'div',
			null,
			data.description ? h( 'p', null, decodeEntities( data.description ) ) : null,
			h(
				'fieldset',
				{ className: 'budgiepay-assets' },
				assets.map( ( a ) =>
					h(
						'label',
						{ key: a.value, style: { display: 'block', margin: '.25em 0' } },
						h( 'input', {
							type: 'radio',
							name: 'budgiepay_asset',
							value: a.value,
							checked: asset === a.value,
							onChange: () => setAsset( a.value ),
						} ),
						' ',
						a.label
					)
				)
			)
		);
	}

	registerPaymentMethod( {
		name: 'budgiepay',
		label: h( 'span', null, title ),
		ariaLabel: title,
		content: h( Content ),
		edit: h( 'p', null, title ),
		canMakePayment: () => assets.length > 0,
		supports: { features: data.supports || [ 'products' ] },
	} );
} )();

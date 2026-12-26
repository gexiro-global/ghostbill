(function () {
	if (
		typeof window === "undefined" ||
		!window.wc ||
		!window.wc.wcBlocksRegistry ||
		!window.wc.wcSettings ||
		!window.wp ||
		!window.wp.element ||
		!window.wp.htmlEntities
	) {
		return;
	}

	var registerPaymentMethod = window.wc.wcBlocksRegistry.registerPaymentMethod;
	var getSetting = window.wc.wcSettings.getSetting;
	var createElement = window.wp.element.createElement;
	var decodeEntities = window.wp.htmlEntities.decodeEntities;

	var settings = getSetting("ghostbill_data", {});
	var labelText = decodeEntities(settings.title || "Monero (XMR)");
	var descriptionText = decodeEntities(
		settings.description || "Pay privately in Monero (XMR) via GhostBill."
	);

	function GhostBillContent() {
		return createElement("p", { style: { margin: 0 } }, descriptionText);
	}

	function GhostBillLabel(props) {
		var PaymentMethodLabel = props.components && props.components.PaymentMethodLabel;
		if (PaymentMethodLabel) {
			return createElement(PaymentMethodLabel, { text: labelText });
		}
		return createElement("span", null, labelText);
	}

	registerPaymentMethod({
		name: "ghostbill",
		label: createElement(GhostBillLabel, null),
		content: createElement(GhostBillContent, null),
		edit: createElement(GhostBillContent, null),
		canMakePayment: function () {
			return true;
		},
		ariaLabel: labelText,
		supports: {
			features: Array.isArray(settings.supports) ? settings.supports : ["products"],
		},
	});
})();

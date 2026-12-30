<?php
/**
 * The few words this plugin prints on documents, in each of the API's document languages.
 * ReceiptEdit prints its own fixed labels (Invoice, Total, VAT ID...) in the chosen language;
 * these are the extra ones the plugin adds, so a German invoice is German throughout.
 *
 * @package ReceiptEdit_Invoices
 */

defined( 'ABSPATH' ) || exit;

/**
 * Printed labels.
 */
class ReceiptEdit_Labels {

	/**
	 * Label table. Keys: order, order_date, payment_method, coupons, shipping, sku, invoice,
	 * credit_for, refund_for, reason, rounding, tax_breakdown, vat, rc_goods, rc_services, customer_note.
	 *
	 * @return array
	 */
	private static function table() {
		$en_goods    = 'Intra-Community supply of goods, exempt from VAT (Article 138, Directive 2006/112/EC). The customer accounts for the VAT.';
		$en_services = 'Reverse charge: the customer accounts for the VAT (Article 196, Directive 2006/112/EC).';
		return array(
			'en' => array( 'Order', 'Order date', 'Payment method', 'Coupons', 'Shipping', 'SKU', 'Invoice', 'Credit note for invoice %s.', 'Refund for order %s', 'Reason', 'Rounding difference', 'Tax breakdown', 'VAT', $en_goods, $en_services, 'Customer note' ),
			'es' => array( 'Pedido', 'Fecha del pedido', 'Método de pago', 'Cupones', 'Envío', 'SKU', 'Factura', 'Nota de crédito de la factura %s.', 'Reembolso del pedido %s', 'Motivo', 'Diferencia de redondeo', 'Desglose de impuestos', 'IVA', 'Entrega intracomunitaria de bienes exenta de IVA (artículo 138 de la Directiva 2006/112/CE). El cliente declara el IVA.', 'Inversión del sujeto pasivo: el IVA lo declara el cliente (artículo 196 de la Directiva 2006/112/CE).', 'Nota del cliente' ),
			'fr' => array( 'Commande', 'Date de commande', 'Mode de paiement', 'Codes promo', 'Livraison', 'Réf.', 'Facture', 'Avoir sur la facture %s.', 'Remboursement de la commande %s', 'Motif', "Écart d'arrondi", 'Détail des taxes', 'TVA', 'Livraison intracommunautaire exonérée de TVA (article 138 de la directive 2006/112/CE).', 'Autoliquidation : TVA due par le preneur (article 196 de la directive 2006/112/CE).', 'Note du client' ),
			'de' => array( 'Bestellung', 'Bestelldatum', 'Zahlungsart', 'Gutscheine', 'Versand', 'Art.-Nr.', 'Rechnung', 'Gutschrift zur Rechnung %s.', 'Erstattung zur Bestellung %s', 'Grund', 'Rundungsdifferenz', 'Steueraufstellung', 'USt.', 'Steuerfreie innergemeinschaftliche Lieferung (Art. 138 MwStSystRL, § 4 Nr. 1b UStG).', 'Steuerschuldnerschaft des Leistungsempfängers (Reverse Charge, Art. 196 MwStSystRL).', 'Anmerkung des Kunden' ),
			'pt' => array( 'Pedido', 'Data do pedido', 'Forma de pagamento', 'Cupons', 'Envio', 'SKU', 'Fatura', 'Nota de crédito da fatura %s.', 'Reembolso do pedido %s', 'Motivo', 'Diferença de arredondamento', 'Detalhe dos impostos', 'IVA', 'Fornecimento intracomunitário de bens isento de IVA (artigo 138.º da Diretiva 2006/112/CE).', 'Autoliquidação: o IVA é devido pelo adquirente (artigo 196.º da Diretiva 2006/112/CE).', 'Nota do cliente' ),
			'it' => array( 'Ordine', "Data dell'ordine", 'Metodo di pagamento', 'Coupon', 'Spedizione', 'Cod. art.', 'Fattura', 'Nota di credito per la fattura %s.', "Rimborso dell'ordine %s", 'Motivo', 'Differenza di arrotondamento', 'Dettaglio imposte', 'IVA', 'Cessione intracomunitaria non imponibile (art. 138 direttiva 2006/112/CE, art. 41 DL 331/93).', 'Inversione contabile: IVA a carico del committente (art. 196 direttiva 2006/112/CE).', 'Nota del cliente' ),
			'nl' => array( 'Bestelling', 'Besteldatum', 'Betaalmethode', 'Kortingscodes', 'Verzending', 'Art.nr.', 'Factuur', 'Creditnota bij factuur %s.', 'Terugbetaling voor bestelling %s', 'Reden', 'Afrondingsverschil', 'Btw-specificatie', 'Btw', 'Intracommunautaire levering, vrijgesteld van btw (artikel 138 Richtlijn 2006/112/EG).', 'Btw verlegd: de afnemer voldoet de btw (artikel 196 Richtlijn 2006/112/EG).', 'Opmerking van de klant' ),
			'hi' => array( 'ऑर्डर', 'ऑर्डर की तिथि', 'भुगतान का तरीका', 'कूपन', 'शिपिंग', 'SKU', 'इनवॉइस', 'इनवॉइस %s के लिए क्रेडिट नोट।', 'ऑर्डर %s का रिफंड', 'कारण', 'राउंडिंग अंतर', 'कर विवरण', 'VAT', $en_goods, $en_services, 'ग्राहक का नोट' ),
			'ar' => array( 'الطلب', 'تاريخ الطلب', 'طريقة الدفع', 'القسائم', 'الشحن', 'رمز المنتج', 'الفاتورة', 'إشعار دائن للفاتورة %s.', 'استرداد للطلب %s', 'السبب', 'فرق التقريب', 'تفاصيل الضريبة', 'ضريبة القيمة المضافة', $en_goods, $en_services, 'ملاحظة العميل' ),
			'zh' => array( '订单', '订单日期', '付款方式', '优惠券', '运费', 'SKU', '发票', '发票 %s 的贷项通知单。', '订单 %s 的退款', '原因', '四舍五入差额', '税费明细', '增值税', $en_goods, $en_services, '客户备注' ),
			'ja' => array( '注文', '注文日', '支払方法', 'クーポン', '送料', 'SKU', '請求書', '請求書 %s に対するクレジットノート。', '注文 %s の返金', '理由', '端数調整', '税額内訳', '付加価値税', $en_goods, $en_services, 'お客様からのメモ' ),
		);
	}

	/**
	 * One printed label.
	 *
	 * @param string $language API language code.
	 * @param string $key      Label key.
	 * @return string
	 */
	public static function get( $language, $key ) {
		$keys  = array( 'order', 'order_date', 'payment_method', 'coupons', 'shipping', 'sku', 'invoice', 'credit_for', 'refund_for', 'reason', 'rounding', 'tax_breakdown', 'vat', 'rc_goods', 'rc_services', 'customer_note' );
		$table = self::table();
		$row   = isset( $table[ $language ] ) ? $table[ $language ] : $table['en'];
		$index = array_search( $key, $keys, true );
		$text  = false === $index ? $key : $row[ $index ];
		/**
		 * Filters a label printed on documents.
		 *
		 * @param string $text     Label.
		 * @param string $key      Label key.
		 * @param string $language Document language.
		 */
		return (string) apply_filters( 'receiptedit_invoices_document_label', $text, $key, $language );
	}
}

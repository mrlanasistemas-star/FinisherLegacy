{{--
    "Comprobante y factura" panel of the paid email: link to the Stripe
    comprobante when it already exists, otherwise where to find it; and the
    CFDI request status. Var: $order (OrderSummary array).
--}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width: 100%; margin: 0 0 32px 0;">
<tr>
<td width="3" bgcolor="#C9AE8B" style="width: 3px; background-color: #C9AE8B; font-size: 0; line-height: 0;">&nbsp;</td>
<td class="fl-text" style="padding: 4px 0 4px 18px; font-size: 14px; line-height: 22px; color: #2B2A28;">
<span style="display: block; margin-bottom: 4px; font-size: 11px; line-height: 16px; font-weight: 700; letter-spacing: 2px; text-transform: uppercase; color: #A88B62;">{{ __('Comprobante y factura') }}</span>
@if ($order['invoice_url'])
<a href="{{ $order['invoice_url'] }}" target="_blank" rel="noopener" style="color: #8A6F4B; font-weight: 600; text-decoration: underline;">{{ __('Descarga tu comprobante de pago') }}</a>.
@else
{{ __('Tu comprobante de pago estará disponible en tu pedido en unos minutos.') }}
@endif
@if ($order['invoice_requested'])
{{ __('Recibimos tus datos fiscales: te enviaremos la factura (CFDI) en cuanto esté timbrada.') }}
@endif
</td>
</tr>
</table>

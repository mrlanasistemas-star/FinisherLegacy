<!--
  Stripe como pasarela principal de Finisher Legacy (2026-12-17): dónde van
  las credenciales, webhook, pruebas, paso a producción, comprobantes y CFDI.
  Si cambias el flujo de pagos, actualiza este archivo y docs/renovacion/pagos.md.
-->

# Stripe — pasarela principal de pagos

Stripe cobra **todo lo que se compra en el sitio web**: la tienda (`/checkout`),
el pago que abre la app en su navegador seguro (`/pago/app/{token}`), las fotos
de fotógrafos, los mensajes de ánimo pagados y las ampliaciones de espacio
(fotos, videos, audios) compradas en la web. OpenPay sigue disponible como
pasarela **secundaria** (se elige en el admin). Las compras **digitales dentro
de la app** siguen yendo por App Store / Google Play (IAP) por reglas de las
tiendas; eso no cambió.

- Formulario: **Stripe Payment Element** (tarjeta de crédito/débito, Apple Pay
  y Google Pay), en MXN, cargado solo en las páginas de pago.
- **Sin meses sin intereses**: cada PaymentIntent se crea con
  `payment_method_options.card.installments.enabled = false` (ver
  `app/Services/Commerce/Payments/StripePaymentGateway.php`).
- Solo `card`: OXXO y otros métodos diferidos no se ofrecen porque se pagan
  días después y el pedido aparta el inventario solo 60 minutos.
- **3D Secure** lo maneja Stripe (modal o redirección de vuelta a la
  confirmación).
- El monto **siempre** se calcula en el servidor a partir del pedido.
- "Pagado" solo lo marca el **webhook firmado** o la **relectura servidor a
  servidor** del PaymentIntent (al volver a la confirmación / poll de la app);
  nunca lo que diga el navegador.

---

## 1. Dónde van las credenciales

Hay dos lugares. **Lo que guardes en el admin tiene prioridad** sobre `.env`
(cada campo por separado); deja un campo vacío para conservar el valor actual.

### A. Admin (recomendado) — `https://TU-DOMINIO/admin/configuracion/pagos`

Permiso: `payments.configure` (rol admin).

| Campo en el admin | Qué pegar | De dónde sale en Stripe |
|---|---|---|
| **Pasarela activa** | Elegir **Stripe** | — |
| **Llave publicable** | `pk_test_…` (pruebas) o `pk_live_…` (producción) | Developers → API keys → Publishable key |
| **Llave secreta** | `sk_test_…` / `sk_live_…` (o restringida `rk_…`) — se guarda **cifrada**, nunca se vuelve a mostrar | Developers → API keys → Secret key |
| **Secreto de firma del webhook** | `whsec_…` — cifrado | Developers → Webhooks → tu endpoint → Signing secret |
| **Comprobante de Stripe en cada pedido pagado** | encendido / apagado | — |
| **Permitir solicitar factura (CFDI)** | encendido / apagado | — |

El modo (**prueba / producción**) se muestra solo, según el prefijo de la llave.
Si la publicable y la secreta son de modos distintos, el admin no deja guardar.
Botón **Probar conexión**: consulta la cuenta de Stripe (`GET /v1/account`),
no cobra nada, y marca el paso en la lista "Para habilitar Stripe".

### B. `.env` del servidor (respaldo)

```dotenv
FINISHER_PAYMENT_GATEWAY=stripe     # stripe | openpay (default: stripe)
STRIPE_KEY=pk_live_...
STRIPE_SECRET=sk_live_...
STRIPE_WEBHOOK_SECRET=whsec_...
FINISHER_STRIPE_INVOICES=true       # comprobante Stripe por pedido pagado
FINISHER_INVOICE_REQUESTS=true      # "Necesito factura" en el checkout
FINISHER_MERCHANT_DISPLAY_NAME="Finisher Legacy"
```

Después de editar `.env`: `php artisan config:cache`. La app móvil **no
necesita llaves de Stripe**: paga en la página web, así que cambiar las llaves o
la pasarela en el admin aplica de inmediato también a la app.

---

## 2. Webhook

En Stripe: **Developers → Webhooks → Add endpoint** (hazlo en modo prueba y
otra vez en modo producción; cada uno tiene su propio `whsec_`).

- **URL:** `https://TU-DOMINIO/api/webhooks/stripe` (el admin la muestra con
  botón Copiar).
- **Eventos:**
  - `payment_intent.succeeded`
  - `payment_intent.payment_failed`
  - `payment_intent.processing`
  - `payment_intent.canceled`
  - `charge.refunded`
- Copia el **Signing secret** (`whsec_…`) al admin.

La firma se verifica con el SDK oficial (`Stripe\Webhook::constructEvent`); un
evento repetido no tiene segundo efecto (recibos por `event_id`). En el admin,
"Última notificación firmada de Stripe" muestra la fecha del último webhook.

---

## 3. Probar (modo prueba)

1. Llaves `pk_test_` / `sk_test_` + webhook de prueba en el admin → Probar conexión.
2. Compra en `/tienda` → Checkout → la página muestra la banda "Modo de prueba".
3. Tarjetas de prueba (cualquier fecha futura, cualquier CVC, cualquier CP):

| Caso | Tarjeta |
|---|---|
| Pago aprobado | `4242 4242 4242 4242` |
| Pide 3D Secure | `4000 0025 0000 3155` |
| Rechazada (genérica) | `4000 0000 0000 0002` |
| Fondos insuficientes | `4000 0000 0000 9995` |
| Tarjeta vencida | `4000 0000 0000 0069` |
| CVC incorrecto | `4000 0000 0000 0127` |
| Tarjeta mexicana (MXN) | `4000 0048 4000 0008` |

4. Revisa: pedido "Pagado" en Admin › Pedidos, comprobante de Stripe en el
   pedido (unos minutos después; requiere el worker de colas), correo "Pago
   confirmado".
5. **Reembolso**: Admin › Pedidos › pedido › Pagos › **Reembolsar** (total).
   Reembolsos parciales: desde el panel de Stripe (llegan por webhook).
6. App móvil: "Pagar" abre `/pago/app/{token}` en el navegador de la app con el
   mismo Payment Element; al confirmar vuelve sola a la app.
7. Stripe CLI (opcional, local): `stripe listen --forward-to localhost:8000/api/webhooks/stripe`
   y usa el `whsec_` que imprime.

## 4. Pasar a producción

1. Activa la cuenta en Stripe (datos fiscales, cuenta bancaria, verificación).
2. Cambia a **pk_live_ / sk_live_** en el admin (o `.env`).
3. Crea el webhook **en modo producción** con los mismos eventos y pega su `whsec_`.
4. Probar conexión → debe decir "modo producción".
5. Compra real de monto bajo y reembolso desde el admin.
6. Ajusta la comisión real de Stripe para el reparto de fotos
   (`PHOTOS_STRIPE_FEE_PERCENT`, `PHOTOS_STRIPE_FEE_FIXED_MINOR` o Admin ›
   Comisiones de fotógrafos).

Requisito del servidor: el **worker de colas** corriendo (`php artisan queue:work`)
para correos y comprobantes.

---

## 5. Comprobantes de Stripe (facturas de pago)

El checkout usa Payment Element (PaymentIntent primero), así que
`invoice_creation` de Stripe Checkout no aplica. Al confirmarse un pedido
pagado con Stripe (`OrderPaid`), un listener en cola
(`App\Listeners\Commerce\IssueStripeInvoiceForPaidOrder` →
`App\Actions\Commerce\IssueStripeInvoice`):

1. Guarda el `receipt_url` del cargo.
2. Crea/reutiliza el **Customer** de Stripe del comprador (`users.stripe_customer_id`).
3. Crea una **Invoice** con una línea por producto (+ envío, − descuento),
   la finaliza y la marca pagada **fuera de banda** (`paid_out_of_band`): no
   se cobra dos veces, el dinero ya entró por el PaymentIntent.
4. Guarda `invoice_url` (página) e `invoice_pdf_url` en el pedido.

Se muestra en: confirmación de compra, **Mis pedidos › pedido**, correo "Pago
confirmado" (o "estará en tu pedido" si aún no existe) y **Admin › Pedido ›
Comprobante y factura** (con botón "Generar comprobante ahora" para reintentar).
Si las líneas no suman el total cobrado, no se crea (se reporta el error).
Stripe Invoicing puede cobrar una comisión por factura pagada; se apaga en el
admin ("Comprobante de Stripe en cada pedido pagado").

## 6. CFDI (factura fiscal mexicana)

- **Checkout:** casilla **"Necesito factura"** → RFC (validado: 12/13
  caracteres con homoclave), nombre o razón social, régimen fiscal y uso del
  CFDI (catálogos SAT, `App\Support\Commerce\CfdiCatalog`), código postal
  fiscal (5 dígitos) y correo opcional. Se guardan en el pedido
  (`orders.billing_details`, `invoice_requested`, `cfdi_status = pending`).
- **Admin › Pedido › Comprobante y factura:** datos fiscales (botón Copiar),
  estado **Factura pendiente / emitida / cancelada**, subir **PDF y XML**
  timbrados (el folio fiscal UUID se lee del XML). El cliente los descarga
  desde su pedido (archivos privados, rutas con permiso).
- **Timbrado automático:** requiere contratar un **PAC** (Facturama, Facturapi,
  SW Sapien, Finkok…). El código deja la interfaz lista:
  `App\Contracts\Commerce\CfdiIssuer` (hoy ligado a `NullCfdiIssuer` en
  `AppServiceProvider`). Implementa `issue(Order): IssuedCfdi` con la API del
  PAC (emisor, CSD del SAT, conceptos del pedido, `billing_details`), cámbialo
  en el binding, y aparece el botón **"Timbrar con PAC"** en el pedido.
- Se apaga en el admin ("Permitir solicitar factura (CFDI)").

## 7. App móvil — contrato

**Sin cambios para la app.** `POST /api/v1/orders/{uuid}/checkout-session`
responde igual (`order_uuid`, `url`, `expires_at`, `return_url`), la página
vuelve a `finisherlegacy://checkout/return?order={uuid}` igual que antes, y la
app sigue releyendo `GET /api/v1/orders/{uuid}` (que ahora también relee el
PaymentIntent de Stripe mientras está pendiente). Lo único distinto es el
formulario que se ve dentro del navegador. El mensaje de error cuando no hay
pasarela configurada (501) ahora nombra a la pasarela activa.

## 8. Archivos

- Backend: `StripePaymentGateway`, `PaymentSettings` (+ `payment_settings`
  columnas `stripe_*`), `UpdatePaymentSettingsRequest`,
  `PaymentSettingsController@test` (`provider=stripe`), `WebCheckoutPayment`,
  `RefundOnlinePayment`, `StripeWebhookController`, `IssueStripeInvoice`,
  `AttachOrderCfdi`, `OrderInvoiceController`, `CfdiIssuer`.
- Front: `components/commerce/StripePaymentElement.vue` (skeleton, overlay,
  errores en español `lib/stripe-errors.ts`), `OrderInvoiceLinks.vue`,
  `admin/orders/OrderInvoicePanel.vue`, `pages/admin/settings/Payments.vue`,
  `pages/store/Checkout.vue`, `CheckoutConfirmation.vue`, `training/CheerPayment.vue`.
- Pruebas: `tests/Feature/Commerce/StripeProductionGatewayTest.php`,
  `OrderInvoicingTest.php` (SDK real contra `tests/Support/FakeStripeHttpClient.php`,
  sin red).

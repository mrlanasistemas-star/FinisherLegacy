<?php

namespace App\Enums;

/**
 * Machine-readable codes for the general `/api/v1/*` surface's
 * `{"error": {"code", ...}}` contract (docs/api/v1.md §Errores). A client
 * branches on `code`, never on the human `message` text, which is allowed
 * to change.
 */
enum ApiErrorCode: string
{
    case ValidationFailed = 'VALIDATION_FAILED';
    case Unauthenticated = 'UNAUTHENTICATED';
    case Forbidden = 'FORBIDDEN';
    case NotFound = 'NOT_FOUND';
    case Conflict = 'CONFLICT';
    case TooManyRequests = 'TOO_MANY_REQUESTS';
    case HttpError = 'HTTP_ERROR';
    case InternalError = 'INTERNAL_ERROR';

    case ParticipantNotEligible = 'PARTICIPANT_NOT_ELIGIBLE';

    // Commerce ecosystem (brief §145).
    case ProductOutOfStock = 'PRODUCT_OUT_OF_STOCK';
    case ProductUnavailable = 'PRODUCT_UNAVAILABLE';
    case PriceNotAvailable = 'PRICE_NOT_AVAILABLE';
    case OrderNotPayable = 'ORDER_NOT_PAYABLE';
    // The Order holds digital goods — never payable from the mobile app (store policies).
    case OrderNotAppPayable = 'ORDER_NOT_APP_PAYABLE';
    // Paid, closed, or a card attempt may still complete — the buyer can't self-cancel it.
    case OrderNotCancellable = 'ORDER_NOT_CANCELLABLE';
    case PaymentAmountMismatch = 'PAYMENT_AMOUNT_MISMATCH';
    case PaymentAlreadyRecorded = 'PAYMENT_ALREADY_RECORDED';
    case PaymentDeclined = 'PAYMENT_DECLINED';
    case LegacyPlatePresaleDuplicate = 'LEGACY_PLATE_PRESALE_DUPLICATE';
    case MediaLimitReached = 'MEDIA_LIMIT_REACHED';
    case MediaTooLarge = 'MEDIA_TOO_LARGE';
    case AssetAlreadyClaimed = 'ASSET_ALREADY_CLAIMED';
    case EventDataSourceNotConfigured = 'EVENT_DATA_SOURCE_NOT_CONFIGURED';
    case ProviderConnectionFailed = 'PROVIDER_CONNECTION_FAILED';
    case InvalidWebhookSignature = 'INVALID_WEBHOOK_SIGNATURE';
    case EventGearAlreadyAssigned = 'EVENT_GEAR_ALREADY_ASSIGNED';
    case CouponNotApplicable = 'COUPON_NOT_APPLICABLE';

    // Final hardening round (consolidation brief §2-§13).
    case LegacyPlateEventRequired = 'LEGACY_PLATE_EVENT_REQUIRED';
    case LegacyPlateModelRequired = 'LEGACY_PLATE_MODEL_REQUIRED';
    case LegacyPlateModelUnavailable = 'LEGACY_PLATE_MODEL_UNAVAILABLE';
    case LegacyPlateQuantityInvalid = 'LEGACY_PLATE_QUANTITY_INVALID';
    case CartEventMismatch = 'CART_EVENT_MISMATCH';
    case PriceCurrencyMismatch = 'PRICE_CURRENCY_MISMATCH';
    case OrderExpired = 'ORDER_EXPIRED';

    // Legacy Moments social layer.
    case SocialActionNotAllowed = 'SOCIAL_ACTION_NOT_ALLOWED';
    case MomentReferenceInvalid = 'MOMENT_REFERENCE_INVALID';

    // Account.
    case SocialAuthUnavailable = 'SOCIAL_AUTH_UNAVAILABLE';
    case SocialAuthInvalidToken = 'SOCIAL_AUTH_INVALID_TOKEN';
    case AccountSuspended = 'ACCOUNT_SUSPENDED';

    // NFC (docs/NFC.md).
    case NfcAlreadyClaimed = 'NFC_ALREADY_CLAIMED';
    case NfcNotClaimable = 'NFC_NOT_CLAIMABLE';
    case NfcTagInUse = 'NFC_TAG_IN_USE';
    case NfcTransferInvalid = 'NFC_TRANSFER_INVALID';
    case TagAlreadyActivated = 'TAG_ALREADY_ACTIVATED';
    case TagNotActivatable = 'TAG_NOT_ACTIVATABLE';
    // Varias tarjetas para la misma medalla (docs/NFC.md §Tarjetas encadenadas).
    case LinkInviteInvalid = 'LINK_INVITE_INVALID';
    case LinkInviteExpired = 'LINK_INVITE_EXPIRED';
    case StoryNotOwned = 'STORY_NOT_OWNED';
    case TagLinkLocked = 'TAG_LINK_LOCKED';

    // In-app purchases — StoreKit / Play Billing (docs/renovacion/compras-dentro-de-app.md).
    case IapNotConfigured = 'IAP_NOT_CONFIGURED';
    case IapVerificationFailed = 'IAP_VERIFICATION_FAILED';
    case IapProductMismatch = 'IAP_PRODUCT_MISMATCH';
    case IapPurchasePending = 'IAP_PURCHASE_PENDING';
    case IapPurchaseNotValid = 'IAP_PURCHASE_NOT_VALID';
    case IapPurchaseOtherAccount = 'IAP_PURCHASE_OTHER_ACCOUNT';
    case IapStoreUnavailable = 'IAP_STORE_UNAVAILABLE';

    // Content PIN (App\Services\Privacy\ContentPin, docs/renovacion/nip.md).
    case ContentLocked = 'CONTENT_LOCKED';
    case PinInvalid = 'PIN_INVALID';
    case PinLocked = 'PIN_LOCKED';
    case PinNotSet = 'PIN_NOT_SET';
    case PinAlreadySet = 'PIN_ALREADY_SET';
}

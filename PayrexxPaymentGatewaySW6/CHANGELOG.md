# Changelog

## [2.1.21]
### Fixed
- Capture a reserved payment on shipping also when the customer started the payment again afterwards, and never capture a reservation when the order is already paid at Payrexx.
- Set the latest order transaction to paid when the reservation belongs to an earlier one, so the customer cannot pay the order again.

## [2.1.20]
### Fixed
- Keep the previous payment link assigned to the order when it cannot be removed at Payrexx during a payment retry, so a later payment on it is still matched.
- Combine sales channel settings with the global settings, so overriding a single value (e.g. the Look & Feel profile) keeps the global API credentials.
- Apple Pay and Google Pay: rebuilt the storefront script for Shopware 6.6 and 6.7, so the wallet availability check works again.
- Capture reserved payments on shipping again, using the latest order transaction, and no longer offer refunds or recurring payments that the plugin does not support.
- Cancel an order transaction from the payment page only when it is not paid at Payrexx, and accept connect credentials only from the Payrexx login window.

## [2.1.19]
### Improvement
- Removed the WIRpay payment method, as WIR Bank discontinues the service on 02.12.2026. Existing WIRpay payment methods are deactivated on update; orders previously paid with WIRpay are not affected.

## [2.1.18]
### Fixed
- Webhook: accept a transaction only if it belongs to the order and gateway it names, and mark the order as paid only when the confirmed amount covers the order total.

## [2.1.17]
### Fixed
- Round basket item, shipping and tax amounts to whole cents, preventing amounts like 19.90 from being transmitted as 19.89.

## [2.1.16]
### Improvement
- Added the Electronic Partner platform (pay.electronicpartner.ch) to the platform selection.

## [2.1.15]
### Fixed
- Load the bundled Payrexx SDK only when it is not already provided by the shop, preventing duplicate class definitions on Composer installations.

## [2.1.14]
### Improvement
- Improved the code to handle one-cent differences during amount comparison.

## [2.1.13]
### Improvement
- Upgraded the Payrexx SDK.

## [2.1.12]
### Improvement
- Improve basket total amount comparison.

## [2.1.11]
### Improvement
- Downgraded the Payrexx SDK to resolve server issues on Webhook.

## [2.1.10]
### Improvement
- Upgraded the Payrexx SDK.

## [2.1.9]
### Improvement
- Improved the code.

## [2.1.8]
### Improvement
- Improved webhook response.

## [2.1.7]
### Info
- Improved code to set cancelUrl in the Store API.

## [2.1.6]
### Feature
- Added **department** field to **company** in API requests.

## [2.1.5]
### Info
- CembraPay changed into Purchase on Account.

## [2.1.4]
### Info
- Fixed refund webhook status.

## [2.1.3]
### Info
- Added a new payment method for VERD.cash.

## [2.1.2]
### Info
- Added a new payment method for Crypto.

## [2.1.1]
### Fixed
- Payrexx Settings on Administration.
- Improved total amount conversion.
- Improved the connect button.

## [2.1.0]
### Feature
- Adds connect button flow.

## [2.0.3]
### Improvement
- Fixed total amount for 0.1 difference.

## [2.0.2]
### Improvement
- Improved the webhook to check paid state.

## [2.0.1]
### Fixed
- Delete payment gateway and manage gateway ids.

## [2.0.0]
### Feature
- Support for Shopware 6.7

## [1.0.49]
### Fixed
- Fixed payment status unconfirmed.

## [1.0.48]
### Feature
- Added a new payment method for CembraPay.
### Improvement
- Improved the code to delete unsuccessful gateway.

## [1.0.47]
### Feature
- Added a new payment method for Powerpay.

## [1.0.46]
### Improvement
- Upgraded Payrexx API to latest.
- Fixed cancellation redirect URL for Store API.

## [1.0.45]
### Fixed
- Bug fix: Resolved an issue for order amount is 0.

## [1.0.44]
### Fixed
- Bug fix: Resolved an issue where deleting a payment gateway for transition change.

### Added
- Added a new cancellation URL to handle unexpected errors.

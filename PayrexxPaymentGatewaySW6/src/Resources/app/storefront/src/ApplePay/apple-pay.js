import Plugin from 'src/plugin-system/plugin.class';

export default class ApplePay extends Plugin {
    init() {
        if ((window.ApplePaySession && ApplePaySession.canMakePayments()) !== true) {
            this.el.closest('.payment-method').style.display = 'none';
            console.warn('Payrexx Apple Pay is not supported on this device/browser');
        }
    }
}

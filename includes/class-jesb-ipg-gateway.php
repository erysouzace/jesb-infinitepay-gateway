<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
class JESB_IPG_Gateway extends WC_Payment_Gateway {
    public function __construct() {
        $this->id                 = 'jesb_infinitepay';
        $this->method_title       = __( 'JESB Payment Gateway for InfinitePay', 'jesb-payment-gateway-for-infinitepay' );
        $this->method_description = __( 'Pagamento hospedado com Pix ou cartão. A aprovação é verificada diretamente na InfinitePay.', 'jesb-payment-gateway-for-infinitepay' );
        $this->has_fields         = false;
        $this->supports           = array( 'products' );
        $this->init_form_fields();
        $this->init_settings();
        $this->enabled     = $this->get_option( 'enabled', 'no' );
        $this->title       = $this->get_option( 'title', __( 'Pix ou cartão — InfinitePay', 'jesb-payment-gateway-for-infinitepay' ) );
        $this->description = $this->get_option( 'description', __( 'Pague com segurança na página da InfinitePay.', 'jesb-payment-gateway-for-infinitepay' ) );
        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
        add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'verify_on_return' ), 5 );
    }
    public function is_available() {
        return parent::is_available() && 'BRL' === get_woocommerce_currency() && '' !== JESB_IPG_API::handle() && JESB_IPG_API::transport_ready();
    }
    public function init_form_fields() {
        $this->form_fields = array(
            'enabled' => array( 'title' => __( 'Ativar/Desativar', 'jesb-payment-gateway-for-infinitepay' ), 'type' => 'checkbox', 'label' => __( 'Ativar InfinitePay no checkout', 'jesb-payment-gateway-for-infinitepay' ), 'default' => 'no' ),
            'handle' => array( 'title' => __( 'InfiniteTag', 'jesb-payment-gateway-for-infinitepay' ), 'type' => 'text', 'description' => __( 'Identificador da conta, sem o símbolo $.', 'jesb-payment-gateway-for-infinitepay' ), 'default' => '', 'desc_tip' => true ),
            'title' => array( 'title' => __( 'Título exibido no checkout', 'jesb-payment-gateway-for-infinitepay' ), 'type' => 'text', 'default' => __( 'Pix ou cartão — InfinitePay', 'jesb-payment-gateway-for-infinitepay' ) ),
            'description' => array( 'title' => __( 'Descrição exibida no checkout', 'jesb-payment-gateway-for-infinitepay' ), 'type' => 'textarea', 'default' => __( 'Pague com segurança na página da InfinitePay.', 'jesb-payment-gateway-for-infinitepay' ) ),
            'debug' => array( 'title' => __( 'Diagnóstico', 'jesb-payment-gateway-for-infinitepay' ), 'type' => 'checkbox', 'label' => __( 'Registrar eventos técnicos sem informações pessoais ou segredos', 'jesb-payment-gateway-for-infinitepay' ), 'default' => 'no' ),
            'diagnostic_info' => array( 'title' => __( 'Diagnóstico de disponibilidade', 'jesb-payment-gateway-for-infinitepay' ), 'type' => 'title', 'description' => JESB_IPG_API::configuration_issues() ? '<strong style="color:#b32d2e">' . esc_html( implode( ' ', JESB_IPG_API::configuration_issues() ) ) . '</strong>' : '<strong style="color:#008a20">' . esc_html__( 'Configuração básica válida: InfiniteTag, BRL e URLs HTTPS.', 'jesb-payment-gateway-for-infinitepay' ) . '</strong><p>' . esc_html__( 'A confirmação de compatibilidade com Blocks e API exige testes reais.', 'jesb-payment-gateway-for-infinitepay' ) . '</p>' ),
            'webhook_info' => array( 'title' => __( 'URL do webhook', 'jesb-payment-gateway-for-infinitepay' ), 'type' => 'title', 'description' => '<code>' . esc_html( rest_url( 'jesb-infinitepay/v1/webhook' ) ) . '</code><p>' . esc_html__( 'Esta URL é enviada automaticamente à InfinitePay em cada link.', 'jesb-payment-gateway-for-infinitepay' ) . '</p>' ),
            'return_info' => array( 'title' => __( 'URL de retorno', 'jesb-payment-gateway-for-infinitepay' ), 'type' => 'title', 'description' => '<code>' . esc_html( wc_get_checkout_url() ) . '</code><p>' . esc_html__( 'O retorno exato é gerado por pedido e já é transmitido à API. Não é necessário cadastrá-lo manualmente.', 'jesb-payment-gateway-for-infinitepay' ) . '</p>' ),
        );
    }
    public function validate_handle_field( $key, $value ) {
        $value = ltrim( trim( sanitize_text_field( (string) $value ) ), '$' );
        if ( '' !== $value && ! preg_match( '/^[a-zA-Z0-9_.-]{2,100}$/D', $value ) ) {
            WC_Admin_Settings::add_error( __( 'InfiniteTag inválida. Utilize apenas letras, números, ponto, hífen ou sublinhado.', 'jesb-payment-gateway-for-infinitepay' ) );
            return $this->get_option( 'handle', '' );
        }
        return $value;
    }
    public function process_payment( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || $order->get_payment_method() !== $this->id ) {
            wc_add_notice( __( 'Pedido inválido para esta forma de pagamento.', 'jesb-payment-gateway-for-infinitepay' ), 'error' );
            return array( 'result' => 'failure' );
        }
        if ( $order->is_paid() ) {
            return array( 'result' => 'success', 'redirect' => $this->get_return_url( $order ) );
        }
        if ( ! JESB_IPG_API::transport_ready() || 'BRL' !== $order->get_currency() || '' === JESB_IPG_API::handle() ) {
            wc_add_notice( __( 'O pagamento requer HTTPS, reais brasileiros e uma InfiniteTag configurada.', 'jesb-payment-gateway-for-infinitepay' ), 'error' );
            return array( 'result' => 'failure' );
        }
        $cents = JESB_IPG_API::cents( $order->get_total() );
        if ( $cents < 100 ) {
            wc_add_notice( __( 'O valor mínimo da InfinitePay é R$ 1,00.', 'jesb-payment-gateway-for-infinitepay' ), 'error' );
            return array( 'result' => 'failure' );
        }
        // Prevent simultaneous checkout requests from generating competing invoices.
        $lock = JESB_IPG_Attempts::lock( $order_id, 'create' );
        if ( ! $lock ) {
            wc_add_notice( __( 'Uma cobrança está sendo preparada. Aguarde e tente novamente.', 'jesb-payment-gateway-for-infinitepay' ), 'notice' );
            return array( 'result' => 'failure' );
        }
        try {
            return $this->create_or_reuse_payment( $order, $cents );
        } finally {
            JESB_IPG_Attempts::unlock( $lock );
        }
    }
    private function create_or_reuse_payment( WC_Order $order, $cents ) {
        // Reload inside the lock to avoid stale metadata from concurrent requests.
        $order = wc_get_order( $order->get_id() );
        if ( $order->is_paid() ) {
            return array( 'result' => 'success', 'redirect' => $this->get_return_url( $order ) );
        }
        $order_id = $order->get_id();
        $old_url = (string) $order->get_meta( '_jesb_ipg_payment_url', true );
        $old_total = (int) $order->get_meta( '_jesb_ipg_amount_cents', true );
        $current = JESB_IPG_Attempts::current( $order );
        $expiry = is_array( $current ) ? (int) ( $current['expires'] ?? 0 ) : 0;
        if ( $old_url ) {
            if ( $old_total !== $cents ) {
                wc_add_notice( __( 'O valor do pedido mudou. A loja deve conciliar a cobrança anterior antes de continuar.', 'jesb-payment-gateway-for-infinitepay' ), 'error' );
                return array( 'result' => 'failure' );
            }
            if ( $expiry === 0 || time() < $expiry ) {
                if ( JESB_IPG_API::is_valid_payment_url( $old_url ) ) {
                    return array( 'result' => 'success', 'redirect' => $old_url );
                }
                wc_add_notice( __( 'O link anterior precisa de verificação manual.', 'jesb-payment-gateway-for-infinitepay' ), 'error' );
                return array( 'result' => 'failure' );
            }
            // An expired link is not reissued automatically. A delayed payment or
            // an unreceived webhook could otherwise produce a second charge.
            $order->update_meta_data( '_jesb_ipg_attention_required', 'yes' );
            $order->save();
            wc_add_notice( __( 'O link expirou. Contate a loja para conciliar a tentativa anterior antes de gerar outra cobrança.', 'jesb-payment-gateway-for-infinitepay' ), 'error' );
            return array( 'result' => 'failure' );
        }
        // Do not change an order NSU after an uncertain earlier network request:
        // retrying the same payload may return the existing InfinitePay link.
        $nsu = (string) $order->get_meta( '_jesb_ipg_order_nsu', true );
        if ( ! $nsu ) {
            $nsu = 'jig-' . $order_id . '-' . wp_generate_password( 24, false, false );
            $order->update_meta_data( '_jesb_ipg_order_nsu', $nsu );
            $order->update_meta_data( '_jesb_ipg_amount_cents', $cents );
            $order->save();
        } elseif ( $old_total !== $cents ) {
            wc_add_notice( __( 'Valor alterado durante tentativa de pagamento. Contate a loja.', 'jesb-payment-gateway-for-infinitepay' ), 'error' );
            return array( 'result' => 'failure' );
        }
        $has_key = defined( 'JESB_INFINITEPAY_API_KEY' ) && '' !== (string) JESB_INFINITEPAY_API_KEY;
        $expiry = $has_key ? time() + DAY_IN_SECONDS : 0;
        // Persist the exact expiry to make retries deterministic.
        if ( is_array( $current ) && array_key_exists( 'expires', $current ) ) {
            $expiry = (int) $current['expires'];
            if ( $has_key && 0 === $expiry ) {
                // An old no-expiration attempt cannot be safely converted into
                // a single-use invoice simply by enabling the API key.
                wc_add_notice( __( 'Já existe uma tentativa sem expiração. Concilie com a loja antes de emitir outra cobrança.', 'jesb-payment-gateway-for-infinitepay' ), 'error' );
                return array( 'result' => 'failure' );
            }
        }
        if ( $expiry > 0 && time() >= $expiry ) {
            $order->update_meta_data( '_jesb_ipg_attention_required', 'yes' );
            $order->save();
            wc_add_notice( __( 'A tentativa anterior expirou antes de obter um link. Solicite conciliação à loja.', 'jesb-payment-gateway-for-infinitepay' ), 'error' );
            return array( 'result' => 'failure' );
        }
        JESB_IPG_Attempts::put( $order, array( 'nsu' => $nsu, 'amount' => $cents, 'expires' => $expiry, 'created' => time() ) );
        $payload = array(
            'handle' => JESB_IPG_API::handle(),
            'items' => JESB_IPG_Checkout_Data::items( $order ),
            'order_nsu' => $nsu,
            'redirect_url' => $this->get_return_url( $order ),
            'webhook_url' => rest_url( 'jesb-infinitepay/v1/webhook' ),
        );
        // Only share the details necessary to prefill the hosted checkout.
        $customer = JESB_IPG_Checkout_Data::customer( $order );
        if ( $customer ) { $payload['customer'] = $customer; }
        $address = JESB_IPG_Checkout_Data::address( $order );
        if ( $address ) { $payload['address'] = $address; }
        // With a server-side API key, prevent paying the same link twice and set a finite lifetime.
        if ( $has_key ) {
            $payload['options'] = array(
                'single_payment' => true,
                'valid_until' => gmdate( 'Y-m-d\TH:i:s\Z', $expiry ),
                'require_delivery_address' => JESB_IPG_Checkout_Data::has_physical_items( $order ),
            );
        }
        $result = JESB_IPG_API::request( 'links', $payload );
        if ( is_wp_error( $result ) ) {
            wc_add_notice( $result->get_error_message(), 'error' );
            return array( 'result' => 'failure' );
        }
        $url = $result['url'] ?? '';
        if ( ! JESB_IPG_API::is_valid_payment_url( $url ) ) {
            JESB_IPG_API::log( 'Link de pagamento inválido ou não reconhecido.', array( 'order_id' => $order_id ), 'error' );
            wc_add_notice( __( 'A InfinitePay não retornou um endereço seguro de pagamento.', 'jesb-payment-gateway-for-infinitepay' ), 'error' );
            return array( 'result' => 'failure' );
        }
        // The payment might have been confirmed by a concurrent webhook while
        // the link request was pending. Never revert a paid order to pending.
        $order = wc_get_order( $order_id );
        if ( $order->is_paid() ) {
            return array( 'result' => 'success', 'redirect' => $this->get_return_url( $order ) );
        }
        $order->update_meta_data( '_jesb_ipg_payment_url', esc_url_raw( $url ) );
        JESB_IPG_Attempts::put( $order, array( 'nsu' => $nsu, 'amount' => $cents, 'expires' => $expiry, 'created' => time() ) );
        $order->save();
        if ( 'pending' !== $order->get_status() ) { $order->update_status( 'pending' ); }
        JESB_IPG_API::log( 'Link de pagamento gerado.', array( 'order_id' => $order_id ) );
        return array( 'result' => 'success', 'redirect' => $url );
    }
    public function verify_on_return( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || $order->get_payment_method() !== $this->id ) { return; }
        // A processor redirect cannot include a WordPress session nonce.
        // The order key is matched first; a payment is never approved without
        // an independent verification at InfinitePay's payment_check endpoint.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- External payment callback authenticated with order key and authoritative API verification.
        if ( ! isset( $_GET['key'] ) || ! is_string( $_GET['key'] ) || ! hash_equals( $order->get_order_key(), sanitize_text_field( wp_unslash( $_GET['key'] ) ) ) ) { return; }
        if ( ! isset( $_GET['transaction_nsu'], $_GET['slug'], $_GET['order_nsu'] ) || ! is_string( $_GET['transaction_nsu'] ) || ! is_string( $_GET['slug'] ) || ! is_string( $_GET['order_nsu'] ) ) { return; }
        $params = array(
            'transaction_nsu' => sanitize_text_field( wp_unslash( $_GET['transaction_nsu'] ) ),
            'slug' => sanitize_text_field( wp_unslash( $_GET['slug'] ) ),
            'order_nsu' => sanitize_text_field( wp_unslash( $_GET['order_nsu'] ) ),
        );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $result = JESB_IPG_Confirmation::verify( $order, $params );
        if ( is_wp_error( $result ) ) {
            if ( in_array( $result->get_error_code(), array( 'jesb_ipg_network', 'jesb_ipg_http', 'jesb_ipg_busy', 'jesb_ipg_unpaid' ), true ) ) {
                JESB_IPG_Reconciliation::queue( $order, $params['order_nsu'], $params['transaction_nsu'], $params['slug'] );
            }
            echo '<p>' . esc_html__( 'A confirmação está em análise. Se o pagamento foi realizado, não pague novamente. A loja poderá verificar sua transação.', 'jesb-payment-gateway-for-infinitepay' ) . '</p>';
        }
    }
}

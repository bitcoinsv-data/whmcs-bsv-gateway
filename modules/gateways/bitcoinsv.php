<?php
/**
 * Bitcoin SV (BSV) payment gateway for WHMCS: the settings and the Pay Now button.
 *
 * WHMCS loads this file by itself, so it stays readable for every PHP version that WHMCS runs on.
 * The code that needs a newer PHP is in the bitcoinsv folder and is loaded by lib/load.php.
 *
 * @author    BSV Data
 * @link      https://github.com/bitcoinsv-data/whmcs-bsv-gateway
 * @copyright 2026 BSV Data
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/bitcoinsv/lib/load.php';

/**
 * @return array
 */
function bitcoinsv_MetaData()
{
    return array(
        'DisplayName' => 'Bitcoin SV (BSV)',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
        'successEmail' => 'Invoice Payment Confirmation',
    );
}

/**
 * @return array
 */
function bitcoinsv_config()
{
    $fields = array(
        'FriendlyName' => array(
            'Type' => 'System',
            'Value' => 'Bitcoin SV (BSV)',
        ),
    );
    $problem = bitcoinsv_requirements();
    if ($problem !== '') {
        $fields['UsageNotes'] = array(
            'Type' => 'System',
            'Value' => '<span style="color:#c62828">' . $problem . '</span>',
        );
    }
    $keyNote = 'Note: Never enter a seed phrase or private key, the Bitcoin SV (BSV) gateway never asks you to.';

    return $fields + array(
        'xpub' => array(
            'FriendlyName' => 'Account extended public key (xpub)',
            'Type' => 'password',
            'Size' => '60',
            'Default' => '',
            'Description' => '<br>From your wallet. Required when Test Mode is off. ' . $keyNote,
        ),
        'policySpeed' => array(
            'FriendlyName' => 'Policy Speed',
            'Type' => 'dropdown',
            'Options' => array(
                'SPEED_MEDIUM' => 'Medium Speed',
                'SPEED_LOWMEDIUM' => 'Low Medium Speed',
                'SPEED_LOW' => 'Low Speed',
            ),
            'Default' => 'SPEED_MEDIUM',
            'Description' => '<br>How many confirmations a payment needs before the invoice is marked paid. Medium Speed (default): 1 confirmation. Low Medium Speed: 2 confirmations. Low Speed: 6 confirmations.',
        ),
        'underpaymentTolerance' => array(
            'FriendlyName' => 'Underpayment Tolerance (%)',
            'Type' => 'text',
            'Size' => '6',
            'Default' => '0',
            'Description' => '<br>Percentage of invoice total by which an underpayment is still accepted (e.g. 2 = accept if paid &ge;98%). Set to 0 to require exact amount.',
        ),
        'testMode' => array(
            'FriendlyName' => 'Test Mode',
            'Type' => 'yesno',
            'Description' => 'Invoices get addresses of the BSV test network. Leave it off with your live xpub.',
        ),
        'tpub' => array(
            'FriendlyName' => 'Test account extended public key (tpub)',
            'Type' => 'password',
            'Size' => '60',
            'Default' => '',
            'Description' => '<br>Required when Test Mode is on.' . bitcoinsv_setup_panel(),
        ),
    );
}

/**
 * Refuses a key or a tolerance that cannot work when the settings are saved.
 *
 * @param array $params
 */
function bitcoinsv_config_validate($params)
{
    if (!bitcoinsv_load()) {
        return;
    }
    $error = \BsvData\Gateway\Whmcs\Module::settingsError((array) $params);
    if ($error !== '' && class_exists('WHMCS\Exception\Module\InvalidConfiguration')) {
        throw new \WHMCS\Exception\Module\InvalidConfiguration($error);
    }
}

/**
 * The Pay Now button of the invoice. It creates nothing and asks no other server.
 *
 * @param array $params
 *
 * @return string
 */
function bitcoinsv_link($params)
{
    if (!bitcoinsv_load()) {
        return 'Bitcoin SV (BSV) payments are not available right now. Please choose another payment method.';
    }

    return \BsvData\Gateway\Whmcs\Module::payButton((array) $params);
}

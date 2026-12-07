<template>
    <div>
        <h2 class="fs_config_title">{{ $t('SparkPost API Settings') }}</h2>
        <el-radio-group size="small" v-model="connection.key_store">
            <el-radio-button value="db">{{ $t('Store in Database') }}</el-radio-button>
            <el-radio-button value="wp_config">{{ $t('Store in wp-config.php') }}</el-radio-button>
        </el-radio-group>

        <template v-if="connection.key_store == 'db'">
            <el-form-item>
                <label for="sparkpost-key">
                    {{ $t('API Key') }}
                </label>

                <InputPassword
                    id="sparkpost-key"
                    v-model="connection.api_key"
                    :disable_help="connection.disable_encryption === 'yes'"
                />

                <error :error="errors.get('api_key')"/>
            </el-form-item>
            <el-form-item>
                <el-checkbox true-value="yes" false-value="no" v-model="connection.disable_encryption">
                    {{ $t('Disable Encryption for API Key (Not Recommended)') }}
                </el-checkbox>
                <p style="color: var(--fsm-danger-fg); margin-top: 0;" v-if="connection.disable_encryption === 'yes'">
                    {{
                        $t('Your API key will be stored as readable text in the database. Only turn this on if a security plugin on this site rotates the WordPress SALT keys, which would otherwise invalidate the encrypted value.')
                    }}
                </p>
            </el-form-item>
        </template>

        <div class="fss_condesnippet_wrapper" v-else-if="connection.key_store == 'wp_config'">
            <el-form-item>
                <label>{{ $t('__WP_CONFIG_INSTRUCTION') }}</label>
                <div class="code_snippet">
                    <textarea readonly style="width: 100%;">define( 'FLUENTMAIL_SPARKPOST_API_KEY', '********************' );</textarea>
                </div>
                <error :error="errors.get('api_key')"/>
            </el-form-item>
        </div>
        <el-form-item>
            <label for="sparkpost-region">{{ $t('Account Region') }}</label>
            <el-select id="sparkpost-region" v-model="connection.region">
                <el-option value="us" :label="$t('US (app.sparkpost.com)')" />
                <el-option value="eu" :label="$t('EU (app.eu.sparkpost.com)')" />
            </el-select>
            <span class="small-help-text">
                {{ $t('Pick the region your SparkPost account was created in. US and EU are separate accounts, and an EU API key works only with EU.') }}
            </span>
        </el-form-item>

        <span class="small-help-text" style="display:block;margin-top:-10px">
            {{ $t('Get an API key:') }}
            <a target="_blank" :href="connection.region === 'eu' ? 'https://app.eu.sparkpost.com/account/api-keys' : 'https://app.sparkpost.com/account/api-keys'">{{ $t('Get API Key.') }}</a>
        </span>

        <el-row class="fsmtp_compact" :gutter="30">
            <el-col :span="12">
                <el-form-item :label="$t('Email Type')">
                    <el-radio-group v-model="connection.mail_type">
                        <el-radio value="transactional">{{ $t('Transactional') }}</el-radio>
                        <el-radio value="marketing">{{ $t('Marketing') }}</el-radio>
                    </el-radio-group>
                    <span class="small-help-text" style="display:block">
                        {{ $t('Transactional mail, such as password resets, gets no SparkPost unsubscribe link. Emails with their own List-Unsubscribe header, such as newsletters, are always sent as marketing.') }}
                    </span>
                </el-form-item>
            </el-col>
        </el-row>
    </div>
</template>

<script>
import InputPassword from '@/Pieces/InputPassword';
import Error from '@/Pieces/Error';

export default {
    name: 'SparkPost',
    props: ['connection', 'errors'],
    components: {
        InputPassword,
        Error
    },
    /*
     * Vue 3 ignores an unknown top-level option, so this handler sat here for
     * years never running: choosing the config-file key store left the typed key
     * in the form and it was posted and stored in the database anyway.
     */
    watch: {
        'connection.key_store'(value) {
            if (value === 'wp_config') {
                this.connection.api_key = '';
            }
        }
    },
    data() {
        return {
            // ...
        };
    },
    created() {
        // A connection saved before the region setting existed sends through the US host.
        if (!this.connection.region) {
            this.connection.region = 'us';
        }
    }
};
</script>

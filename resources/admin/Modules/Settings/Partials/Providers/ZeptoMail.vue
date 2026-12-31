<template>
    <div>
        <h2 class="fs_config_title">{{ $t('Zoho CPaaS (ZeptoMail) API Settings') }}</h2>
        <el-radio-group size="small" v-model="connection.key_store">
            <el-radio-button value="db">{{ $t('Store in Database') }}</el-radio-button>
            <el-radio-button value="wp_config">{{ $t('Store in wp-config.php') }}</el-radio-button>
        </el-radio-group>

        <template v-if="connection.key_store == 'db'">
            <el-form-item>
                <label for="zeptomail-key">
                    {{ $t('Send Mail Token') }}
                </label>

                <InputPassword
                    id="zeptomail-key"
                    v-model="connection.api_key"
                    :disable_help="connection.disable_encryption === 'yes'"
                />
                <error :error="errors.get('api_key')" />
            </el-form-item>

            <el-form-item>
                <el-checkbox true-value="yes" false-value="no" v-model="connection.disable_encryption">
                    {{ $t('Disable Encryption for API Token (Not Recommended)') }}
                </el-checkbox>
                <p style="color: var(--fsm-danger-fg); margin-top: 0;" v-if="connection.disable_encryption === 'yes'">
                    {{
                        $t('Your API token will be stored as readable text in the database. Only turn this on if a security plugin on this site rotates the WordPress SALT keys, which would otherwise invalidate the encrypted value.')
                    }}
                </p>
            </el-form-item>
        </template>

        <div class="fss_condesnippet_wrapper" v-else-if="connection.key_store == 'wp_config'">
            <el-form-item>
                <label>{{ $t('__WP_CONFIG_INSTRUCTION') }}</label>
                <div class="code_snippet">
                    <textarea readonly style="width: 100%;">define( 'FLUENTMAIL_ZEPTOMAIL_API_KEY', '********************' );</textarea>
                </div>
                <error :error="errors.get('api_key')" />
            </el-form-item>
        </div>

        <el-form-item>
            <label for="zeptomail-region">{{ $t('Zoho Data Center') }}</label>
            <el-select id="zeptomail-region" v-model="connection.region">
                <el-option value="com" :label="$t('United States (zoho.com)')" />
                <el-option value="eu" :label="$t('Europe (zoho.eu)')" />
                <el-option value="in" :label="$t('India (zoho.in)')" />
                <el-option value="com.au" :label="$t('Australia (zoho.com.au)')" />
                <el-option value="jp" :label="$t('Japan (zoho.jp)')" />
                <el-option value="ca" :label="$t('Canada (zohocloud.ca)')" />
                <el-option value="sa" :label="$t('Saudi Arabia (zoho.sa)')" />
                <el-option value="com.cn" :label="$t('China (zoho.com.cn)')" />
            </el-select>
        </el-form-item>
    </div>
</template>

<script>
import InputPassword from '@/Pieces/InputPassword';
import Error from '@/Pieces/Error';

export default {
    name: 'ZeptoMail',
    props: ['connection', 'errors'],
    components: {
        InputPassword,
        Error
    },
    watch: {
        'connection.key_store'(value) {
            if (value === 'wp_config') {
                this.connection.api_key = '';
            }
        }
    }
};
</script>

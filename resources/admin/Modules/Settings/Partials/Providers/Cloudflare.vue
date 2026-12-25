<template>
    <div>
        <h2 class="fs_config_title">{{ $t('Cloudflare Email API Settings') }}</h2>

        <el-radio-group size="small" v-model="connection.key_store">
            <el-radio-button value="db">{{ $t('Store in Database') }}</el-radio-button>
            <el-radio-button value="wp_config">{{ $t('Store in wp-config.php') }}</el-radio-button>
        </el-radio-group>

        <template v-if="connection.key_store == 'db'">
            <el-form-item>
                <label for="cloudflare-key">
                    {{ $t('API Token') }}
                </label>

                <InputPassword
                    id="cloudflare-key"
                    v-model="connection.api_key"
                    :disable_help="connection.disable_encryption === 'yes'"
                />
                <error :error="errors.get('api_key')"/>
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
                    <textarea readonly style="width: 100%;">define( 'FLUENTMAIL_CLOUDFLARE_API_KEY', '********************' );
define( 'FLUENTMAIL_CLOUDFLARE_ACCOUNT_ID', 'your-cloudflare-account-id' );</textarea>
                </div>
                <error :error="errors.get('api_key')"/>
            </el-form-item>
        </div>

        <el-form-item :label="$t('Cloudflare Account ID')">
            <el-input
                type="text"
                :placeholder="$t('Your Cloudflare Account ID')"
                v-model="connection.account_id"
            ></el-input>
            <error :error="errors.get('account_id')"/>
        </el-form-item>

    </div>
</template>

<script>
import InputPassword from '@/Pieces/InputPassword';
import Error from '@/Pieces/Error';

export default {
    name: 'Cloudflare',
    props: ['connection', 'errors'],
    components: {
        InputPassword,
        Error
    },
    data() {
        return {};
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

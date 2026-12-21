<template>
    <div>
        <h2 class="fs_config_title">{{ $t('AhaSend API Settings') }}</h2>
        <el-radio-group size="small" v-model="connection.key_store">
            <el-radio-button value="db">{{ $t('Store in Database') }}</el-radio-button>
            <el-radio-button value="wp_config">{{ $t('Store in wp-config.php') }}</el-radio-button>
        </el-radio-group>

        <template v-if="connection.key_store === 'db'">
            <el-form-item>
                <label for="ahasend-account">{{ $t('AhaSend Account ID') }}</label>
                <el-input id="ahasend-account" v-model="connection.account_id" />
                <error :error="errors.get('account_id')" />
            </el-form-item>
            <el-form-item>
                <label for="ahasend-key">{{ $t('API Key') }}</label>
                <InputPassword id="ahasend-key" v-model="connection.api_key" />
                <error :error="errors.get('api_key')" />
            </el-form-item>
        </template>

        <div v-else class="fss_condesnippet_wrapper">
            <el-form-item>
                <label>{{ $t('__WP_CONFIG_INSTRUCTION') }}</label>
                <div class="code_snippet">
                    <textarea readonly style="width: 100%;">define( 'FLUENTMAIL_AHASEND_ACCOUNT_ID', 'your-account-id' );
define( 'FLUENTMAIL_AHASEND_API_KEY', 'your-api-key' );</textarea>
                </div>
                <error :error="errors.get('account_id')" />
                <error :error="errors.get('api_key')" />
            </el-form-item>
        </div>
        <el-alert v-if="errors.get('connection')" type="error" :closable="false">
            {{ errors.get('connection') }}
        </el-alert>
    </div>
</template>

<script>
import InputPassword from '@/Pieces/InputPassword';
import Error from '@/Pieces/Error';

export default {
    name: 'AhaSend',
    props: ['connection', 'errors'],
    components: { InputPassword, Error },
    watch: {
        'connection.key_store'(value) {
            if (value === 'wp_config') {
                this.connection.api_key = '';
                this.connection.account_id = '';
            }
        }
    }
};
</script>

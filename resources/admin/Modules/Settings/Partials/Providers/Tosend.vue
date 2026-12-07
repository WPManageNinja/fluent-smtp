<template>
    <div>
        <h2 class="fs_config_title">{{ $t('toSend API Settings') }}</h2>

        <!--
            Shown while no key is entered (a new connection, or one being set up), and
            gone once toSend is connected. Keep the facts in step with tosend.com/pricing:
            a 30-day trial, then a monthly plan; there is no free tier.
        -->
        <div v-if="showIntro" class="tosend_signup_hint">
            <img class="tosend_signup_mark" :src="appVars.images_url + 'tosend-mark.svg'" alt=""/>
            <div>
                <p>{{ $t("toSend sends your site's transactional and opt-in marketing email. Try it free for 30 days with 5,000 emails, no card needed. After that it's $5 a month with 12,500 emails included.") }}</p>
                <el-button tag="a" target="_blank" rel="noopener" :href="signupUrl">
                    {{ $t('Get started with toSend') }} &rarr;
                </el-button>
            </div>
        </div>

        <!-- The steps, folded: most people open this once, and some never need it. -->
        <details class="tosend_steps">
            <summary>{{ $t('How do I get an API key?') }}</summary>
            <ol style="margin: 6px 0 0 18px; padding: 0;">
                    <li>
                        {{ $t('Sign in to') }}
                        <a target="_blank" rel="noopener" href="https://dash.tosend.com/">{{ $t('your toSend dashboard') }}</a>
                        {{ $t('and add your sending domain.') }}
                    </li>
                    <li>{{ $t('Publish the SPF, DKIM, and DMARC DNS records toSend shows for that domain and wait for verification.') }}</li>
                    <li>
                        {{ $t('Open') }}
                        <a target="_blank" rel="noopener" href="https://dash.tosend.com/app/api-keys">{{ $t('API Keys') }}</a>
                        {{ $t('and create a new key, then copy its value.') }}
                    </li>
                    <li>{{ $t('Paste the key below, enter a From Email on the verified domain, and save.') }}</li>
                </ol>
                <p style="margin: 8px 0 0;">
                    {{ $t('Full guide:') }}
                    <a target="_blank" rel="noopener" href="https://tosend.com/docs/guide/wordpress/">tosend.com/docs/guide/wordpress</a>
                </p>
        </details>

        <!--
            The key first; where it is kept is a quiet choice under it. The storage toggle
            and the encryption opt-out sat above and below the field at full weight, and a
            new user read them as steps they had to make sense of before pasting a key.
        -->
        <template v-if="connection.key_store == 'db'">
            <el-form-item>
                <label for="fluentmailer-key">
                    {{ $t('API Key') }}
                </label>
                <InputPassword
                    id="fluentmailer-key"
                    placeholder="tsend_xxxxxxx"
                    v-model="connection.api_key"
                    :disable_help="connection.disable_encryption === 'yes'"
                />
                <error :error="errors.get('api_key')"/>
            </el-form-item>
            <div class="tosend_key_options">
                <el-button link @click="connection.key_store = 'wp_config'">
                    {{ $t('Store the key in wp-config.php instead') }}
                </el-button>
                <details :open="connection.disable_encryption === 'yes'">
                    <summary>{{ $t('Encryption options') }}</summary>
                    <el-checkbox true-value="yes" false-value="no" v-model="connection.disable_encryption">
                        {{ $t('Disable Encryption for API Key (Not Recommended)') }}
                    </el-checkbox>
                    <p style="color: var(--fsm-danger-fg); margin: 4px 0 0;" v-if="connection.disable_encryption === 'yes'">
                        {{
                            $t('Your API key will be stored as readable text in the database. Only turn this on if a security plugin on this site rotates the WordPress SALT keys, which would otherwise invalidate the encrypted value.')
                        }}
                    </p>
                </details>
            </div>
        </template>

        <div class="fss_condesnippet_wrapper" v-else-if="connection.key_store == 'wp_config'">
            <el-form-item>
                <label>{{ $t('__WP_CONFIG_INSTRUCTION') }}</label>
                <div class="code_snippet">
                    <textarea readonly style="width: 100%;">define( 'FLUENTMAIL_TOSEND_API_KEY', '********************' );</textarea>
                </div>
                <error :error="errors.get('api_key')"/>
            </el-form-item>
            <div class="tosend_key_options">
                <el-button link @click="connection.key_store = 'db'">
                    {{ $t('Store the key in the database instead') }}
                </el-button>
            </div>
        </div>

        <el-form-item>
            <label>{{ $t('Additional Sender Emails') }}</label>
            <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:flex-start; margin-bottom:6px;">
                <el-tag
                    v-for="email in additional_senders"
                    :key="email"
                    closable
                    @close="removeAdditional(email)"
                    style="margin:0;"
                >{{ email }}</el-tag>
            </div>
            <div class="fsm_field_group" style="display:flex; gap:8px;">
                <el-input
                    v-model="newAdditional"
                    :placeholder="$t('sender@yourdomain.com')"
                    style="max-width: 320px;"
                    @keyup.enter="addAdditional"
                />
                <el-button @click="addAdditional" :disabled="!newAdditional">
                    {{ $t('Add') }}
                </el-button>
            </div>
            <p v-if="addError" style="color:var(--fsm-danger-fg); font-size:12px; margin:4px 0 0;">{{ addError }}</p>
            <p class="small-help-text" style="font-size:12px; margin:6px 0 0; color:var(--fsm-text-light);">
                {{ $t('Add more From addresses that route through this toSend connection. Each email must be on a domain verified in your toSend account — this is checked when you save.') }}
            </p>
            <error :error="errors.get('additional_senders')"/>
        </el-form-item>

    </div>
</template>

<script>
import InputPassword from '@/Pieces/InputPassword';
import Error from '@/Pieces/Error';

export default {
    name: 'ToSend',
    props: ['connection', 'errors', 'is_new'],
    components: {
        InputPassword,
        Error
    },
    data() {
        return {
            newAdditional: '',
            addError: ''
        };
    },
    created() {
        if (!Array.isArray(this.connection.additional_senders)) {
            this.connection.additional_senders = [];
        }
    },
    computed: {
        showIntro() {
            return this.connection.key_store !== 'wp_config' && !this.connection.api_key;
        },
        signupUrl() {
            return 'https://dash.tosend.com/register?utm_source=fluentsmtp&utm_medium=plugin&utm_campaign=connection-form';
        },
        additional_senders() {
            return Array.isArray(this.connection.additional_senders) ? this.connection.additional_senders : [];
        }
    },
    watch: {
        'connection.key_store'(value) {
            if (value === 'wp_config') {
                this.connection.api_key = '';
            }
        }
    },
    methods: {
        addAdditional() {
            this.addError = '';
            const email = (this.newAdditional || '').trim().toLowerCase();
            if (!email) return;

            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                this.addError = this.$t('Please enter a valid email address.');
                return;
            }

            if (this.connection.sender_email && email === String(this.connection.sender_email).toLowerCase()) {
                this.addError = this.$t('This email is already the primary sender.');
                return;
            }

            if (this.additional_senders.includes(email)) {
                this.addError = this.$t('This email is already in the list.');
                return;
            }

            this.connection.additional_senders = [...this.additional_senders, email];
            this.newAdditional = '';
        },
        removeAdditional(email) {
            this.connection.additional_senders = this.additional_senders.filter(e => e !== email);
        }
    }
};
</script>

<style lang="scss">
.tosend_signup_hint {
    display: flex;
    align-items: flex-start;
    gap: 14px;
    margin-bottom: 16px;
    padding: 14px 16px;
    background: var(--fsm-surface-sunk);
    border: 1px solid var(--fsm-border);
    border-radius: 8px;

    /* WordPress admin underlines every link, the button rendered as one too. */
    .el-button {
        text-decoration: none;
    }

    p {
        margin: 0 0 10px;
        font-size: 13px;
        line-height: 1.6;
        color: var(--fsm-text);
    }
}

.tosend_signup_mark {
    flex: none;
    width: 26px;
    height: 26px;
    margin-top: 2px;
}

.tosend_key_options {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 6px 20px;
    margin: -8px 0 18px;
    font-size: 13px;

    > .el-button {
        font-size: 13px;
        text-decoration: underline;
        text-underline-offset: 2px;
    }

    summary {
        cursor: pointer;
        color: var(--fsm-text-light);
    }

    details[open] {
        flex-basis: 100%;
    }
}

.tosend_steps {
    margin: 0 0 16px;
    font-size: 13px;
    line-height: 1.6;
    color: var(--fsm-text-mid);

    summary {
        cursor: pointer;
        width: max-content;
        color: var(--fsm-accent);
        font-weight: 500;
        text-decoration: underline;
        text-underline-offset: 2px;
    }

    ol {
        margin: 8px 0 0 18px;
        padding: 0;
    }

    p {
        margin: 8px 0 0;
    }
}
</style>

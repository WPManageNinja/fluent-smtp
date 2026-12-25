<template>
    <div>
        <h2 class="fs_config_title">{{ $t('API key') }}</h2>

        <!--
            Where the key is kept, as two plain choices. The help for getting a key, and
            what toSend is, sit in TosendSidebar on a new connection, so this stays a form.
        -->
        <p class="tosend_field_label" id="tosend-store-label">{{ $t('Where should FluentSMTP keep it?') }}</p>
        <!-- Native radios, so arrow keys move between the two and the label names the group. -->
        <div class="tosend_store_options" role="radiogroup" aria-labelledby="tosend-store-label">
            <label class="tosend_store_option" :class="{ is_active: connection.key_store !== 'wp_config' }">
                <input type="radio" class="tosend_store_input" name="tosend_key_store" value="db" v-model="connection.key_store"/>
                <span class="tosend_store_dot" aria-hidden="true"></span>
                <span>
                    <strong>{{ $t('In the database') }}</strong>
                    <span>{{ $t('Paste it below. Encrypted with your WordPress SALT keys.') }}</span>
                </span>
            </label>
            <label class="tosend_store_option" :class="{ is_active: connection.key_store === 'wp_config' }">
                <input type="radio" class="tosend_store_input" name="tosend_key_store" value="wp_config" v-model="connection.key_store"/>
                <span class="tosend_store_dot" aria-hidden="true"></span>
                <span>
                    <strong>{{ $t('In wp-config.php') }}</strong>
                    <span>{{ $t('Define a constant. The key never enters the database.') }}</span>
                </span>
            </label>
        </div>

        <template v-if="connection.key_store == 'db'">
            <el-form-item>
                <label for="fluentmailer-key">
                    {{ $t('API Key') }}
                </label>
                <InputPassword
                    id="fluentmailer-key"
                    placeholder="tsend_xxxxxxx"
                    v-model="connection.api_key"
                    :disable_help="true"
                />
                <error :error="errors.get('api_key')"/>
            </el-form-item>
            <div class="tosend_encryption">
                <el-checkbox true-value="yes" false-value="no" v-model="connection.disable_encryption">
                    {{ $t('Store without encryption (only if a security plugin rotates your SALT keys)') }}
                </el-checkbox>
                <p v-if="connection.disable_encryption === 'yes'">
                    {{
                        $t('Your API key will be stored as readable text in the database. Only turn this on if a security plugin on this site rotates the WordPress SALT keys, which would otherwise invalidate the encrypted value.')
                    }}
                </p>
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
        </div>

        <!-- Most sites send from one address; the list opens on request, or when it has entries. -->
        <p v-if="!showAdditional" class="tosend_more">
            <el-button link @click="additionalOpen = true">+ {{ $t('Add more sender emails') }}</el-button>
            <span>{{ $t('optional') }}</span>
        </p>
        <el-form-item v-if="showAdditional">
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
            addError: '',
            additionalOpen: false
        };
    },
    created() {
        // A connection saved without a store (or with an empty one) keeps its key in the database.
        if (this.connection.key_store !== 'wp_config') {
            this.connection.key_store = 'db';
        }
        if (!Array.isArray(this.connection.additional_senders)) {
            this.connection.additional_senders = [];
        }
    },
    computed: {
        showAdditional() {
            return this.additionalOpen || this.additional_senders.length > 0;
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
.tosend_field_label {
    margin: -6px 0 10px;
    font-size: 13px;
    color: var(--fsm-text-mid);
}

.tosend_store_options {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 14px;
    margin-bottom: 18px;

    @media (max-width: 782px) {
        grid-template-columns: 1fr;
    }
}

.tosend_store_option {
    position: relative;
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 12px 14px;
    text-align: left;
    font: inherit;
    background: var(--fsm-surface);
    border: 1px solid var(--fsm-border-strong);
    border-radius: 8px;
    cursor: pointer;

    strong {
        display: block;
        font-size: 13px;
        font-weight: 600;
        color: var(--fsm-heading);
    }

    strong + span {
        display: block;
        margin-top: 2px;
        font-size: 12px;
        line-height: 1.5;
        color: var(--fsm-text-mid);
    }

    &.is_active {
        border-color: var(--fsm-accent);
        box-shadow: 0 0 0 1px var(--fsm-accent);
    }
}

.tosend_store_input {
    position: absolute;
    opacity: 0;
    pointer-events: none;
}

.tosend_store_option:focus-within {
    outline: 2px solid var(--fsm-accent);
    outline-offset: 2px;
}

.tosend_store_dot {
    flex: none;
    width: 16px;
    height: 16px;
    margin-top: 1px;
    border-radius: 50%;
    border: 1px solid var(--fsm-border-strong);

    .is_active & {
        border: 5px solid var(--fsm-accent);
    }
}

.tosend_encryption {
    margin: -8px 0 18px;

    .el-checkbox__label {
        font-size: 12px;
        color: var(--fsm-text-mid);
    }

    p {
        margin: 4px 0 0;
        font-size: 12px;
        color: var(--fsm-danger-fg);
    }
}

.tosend_more {
    display: flex;
    align-items: baseline;
    gap: 8px;
    margin: 0;

    .el-button {
        font-size: 13px;
        text-decoration: underline;
        text-underline-offset: 2px;
    }

    span {
        font-size: 12px;
        color: var(--fsm-text-light);
    }
}
</style>

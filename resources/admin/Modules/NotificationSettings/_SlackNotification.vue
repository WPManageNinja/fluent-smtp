<template>
    <div class="fss_alert_settings">
        <div v-if="!isConfigured">
            <div v-if="configure_state == 'form'">
                <p class="fss_alert_settings__intro">
                    {{ $t('__SLACK_INTRO') }} <a target="_blank" rel="noopener" href="https://fluentsmtp.com/docs/email-sending-error-notification-slack/">{{ $t('Read the documentation') }}</a>.
                </p>

                <el-form class="fss_compact_form fss_alert_settings__form" :model="newForm" label-position="top">
                    <el-form-item :label="$t('Your Email Address')">
                        <el-input v-model="newForm.user_email" :placeholder="$t('Email Address')"/>
                    </el-form-item>
                    <el-form-item>
                        <el-checkbox v-model="newForm.terms" true-value="yes" false-value="no">
                            <div v-html="$t('__SLACK_TERMS')"></div>
                        </el-checkbox>
                    </el-form-item>
                    <el-form-item>
                        <el-button @click="registerSite()" v-loading="processing"
                                   :disabled="newForm.terms != 'yes' || !newForm.user_email || processing"
                                   type="primary">
                            {{ $t('Continue to Slack') }}
                        </el-button>
                    </el-form-item>
                </el-form>
                <p class="fss_alert_settings__privacy-note">{{ $t('FluentSMTP does not store your notification data. ')}} <a target="_blank" rel="noopener" href="https://fluentsmtp.com/docs/email-sending-error-notification-slack/">{{ $t('Read the documentation') }}</a>.</p>
                <el-button link type="primary" @click="configure_state = 'webhook'">{{ $t('Use my own Slack webhook URL instead') }}</el-button>
            </div>
            <div v-else>
                <p class="fss_alert_settings__intro">
                    {{ $t('__SLACK_WEBHOOK_INTRO') }} <a target="_blank" rel="noopener" href="https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/">{{ $t('How to create a Slack webhook') }}</a>.
                </p>
                <el-form class="fss_compact_form fss_alert_settings__form" :model="webhookForm" label-position="top" @submit.prevent>
                    <el-form-item :label="$t('Webhook URL')">
                        <el-input v-model="webhookForm.webhook_url" placeholder="https://hooks.slack.com/services/"/>
                    </el-form-item>
                    <el-form-item>
                        <el-button @click="saveWebhook()" v-loading="processing"
                                   :disabled="!webhookForm.webhook_url || processing"
                                   type="primary">
                            {{ $t('Connect') }}
                        </el-button>
                    </el-form-item>
                </el-form>
                <el-button link type="primary" @click="configure_state = 'form'">{{ $t('Use the FluentSMTP Slack bot instead') }}</el-button>
            </div>
        </div>
        <div v-else>
            <slack-info :notification_settings="notification_settings" :channel_config="channel_config" @back="$emit('back')"/>
        </div>
    </div>
</template>

<script type="text/babel">
import SlackInfo from './_SlackWebhookInfo.vue';

export default {
    name: 'SlackNotification',
    components: {SlackInfo},
    props: {
        notification_settings: {
            type: Object,
            default: () => {
                return {}
            }
        },
        channel_key: {
            type: String,
            default: 'slack'
        },
        channel_config: {
            type: Object,
            default: () => ({})
        }
    },
    computed: {
        isConfigured() {
            return this.notification_settings.slack && this.notification_settings.slack.status == 'yes' && this.notification_settings.slack.webhook_url;
        }
    },
    data() {
        return {
            configure_state: 'form',
            processing: false,
            newForm: {
                user_email: '',
                terms: 'no',
                site_pin: '',
                site_token: ''
            },
            webhookForm: {
                webhook_url: ''
            },
        }
    },
    methods: {
        saveWebhook() {
            this.processing = true;
            this.$post('settings/slack/webhook', {
                settings: this.webhookForm
            })
                .then((response) => {
                    this.$notify.success(response.data.message);
                    window.location.reload();
                })
                .catch((errors) => {
                    this.$notify.error(this.$errorMessage(errors));
                })
                .always(() => {
                    this.processing = false;
                });
        },
        registerSite() {
            this.processing = true;
            this.$post('settings/slack/register', {
                settings: this.newForm
            })
                .then((response) => {
                    this.$notify.success(response.data.message);
                    // redirect to slack
                    window.location.href = response.data.redirect_url;
                })
                .catch((errors) => {
                    this.$notify.error(this.$errorMessage(errors));
                })
                .always(() => {
                    this.processing = false;
                });
        },
    },
    mounted() {
        this.newForm.user_email = this.appVars.user_email;
    }
}
</script>

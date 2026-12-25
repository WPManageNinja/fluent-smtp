<template>
    <!--
        One screen for the channels that are only a URL to post to. Teams is one of
        them: what differs is the message the server sends, and that the webhook's
        own message can be edited. That form stays open once connected, because it
        takes a few test messages to get a format right.
    -->
    <div class="fss_alert_settings">
        <div v-if="isConfigured" class="fss_alert_info">
            <p class="fss_alert_info__description">
                {{ isTeams ? $t('__TEAMS_NOTIFICATION_ENABLED') : $t('__WEBHOOK_NOTIFICATION_ENABLED') }}
            </p>
            <channel-actions
                :channel_key="channel_key"
                :channel_title="channel_config.title"
                :test_blocked_reason="hasUnsavedChanges ? $t('Save your changes first. The test uses the saved settings.') : ''"
            />
        </div>
        <p v-else class="fss_alert_settings__intro">
            <template v-if="isTeams">
                {{ $t('__TEAMS_INTRO') }} <a target="_blank" rel="noopener" href="https://support.microsoft.com/en-us/workflows/send-messages-in-teams-using-incoming-webhooks">{{ $t('How to create a Teams webhook') }}</a>.
            </template>
            <template v-else>{{ $t('__WEBHOOK_INTRO') }}</template>
        </p>
        <template v-if="!isConfigured || !isTeams">
            <el-form class="fss_compact_form fss_alert_settings__form" :model="newForm" label-position="top" @submit.prevent>
                <el-form-item :label="$t('Webhook URL')">
                    <!-- The saved URL is a secret and never comes back to the browser. -->
                    <el-input v-model="newForm.webhook_url"
                              :placeholder="isConfigured ? $t('Saved. Leave empty to keep it.') : 'https://'"/>
                </el-form-item>
                <el-form-item v-if="!isTeams" :label="$t('Request body (JSON)')">
                    <el-input v-model="newForm.body_template" type="textarea" :rows="14" spellcheck="false"
                              class="fss_alert_settings__template"/>
                    <p class="fss_alert_settings__hint">{{ $t('__WEBHOOK_TEMPLATE_HELP') }}</p>
                    <p class="fss_alert_settings__hint">{{ $t('For Google Chat or Mattermost, use:') }} <code>{{ chatTemplate }}</code></p>
                    <p class="fss_alert_settings__hint">{{ $t('Placeholders:') }} <code>{{ placeholders }}</code></p>
                </el-form-item>
                <el-form-item>
                    <el-button @click="registerSite()" v-loading="processing"
                               :disabled="processing || (isConfigured ? !hasUnsavedChanges : !newForm.webhook_url)"
                               type="primary">
                        {{ isConfigured ? $t('Save Changes') : $t('Connect') }}
                    </el-button>
                </el-form-item>
            </el-form>
            <p class="fss_alert_settings__privacy-note">{{ $t('__WEBHOOK_PRIVACY') }}</p>
        </template>
    </div>
</template>

<script type="text/babel">
import ChannelActions from './_ChannelActions.vue';

export default {
    name: 'WebhookNotification',
    components: {ChannelActions},
    emits: ['saved', 'back'],
    props: {
        notification_settings: {
            type: Object,
            default: () => {
                return {}
            }
        },
        channel_key: {
            type: String,
            default: 'webhook'
        },
        channel_config: {
            type: Object,
            default: () => ({})
        }
    },
    watch: {
        // The form can be opened before the channel list, which has the default body, has arrived.
        'channel_config.default_template'(template) {
            this.savedTemplate = this.savedTemplate || template;
            this.newForm.body_template = this.newForm.body_template || template;
        }
    },
    computed: {
        isTeams() {
            return this.channel_key === 'teams';
        },
        isConfigured() {
            const settings = this.notification_settings[this.channel_key];
            return settings && settings.status == 'yes' && settings.webhook_url;
        },
        hasUnsavedChanges() {
            return !!this.newForm.webhook_url || this.newForm.body_template !== this.savedTemplate;
        },
        // In the markup, Vue would read the braces as its own.
        placeholders() {
            return (this.channel_config.placeholders || []).map((name) => `{{${name}}}`).join(' ');
        }
    },
    data() {
        const settings = this.notification_settings[this.channel_key] || {};
        const template = settings.body_template || this.channel_config.default_template || '';

        return {
            processing: false,
            chatTemplate: '{"text": "{{message}}"}',
            savedTemplate: template,
            newForm: {
                webhook_url: '',
                body_template: template
            },
        }
    },
    methods: {
        registerSite() {
            const sent = {...this.newForm};

            this.processing = true;
            this.$post(`settings/${this.channel_key}/register`, {
                settings: sent
            })
                .then((response) => {
                    this.$notify.success(response.data.message);
                    // An empty body is saved as the default one.
                    this.savedTemplate = sent.body_template.trim() || this.channel_config.default_template || '';
                    // What was typed while it was saving stays, and is not saved yet.
                    if (this.newForm.webhook_url === sent.webhook_url) {
                        this.newForm.webhook_url = '';
                    }
                    if (this.newForm.body_template === sent.body_template) {
                        this.newForm.body_template = this.savedTemplate;
                    }
                    // Not a page reload: that closes this form, and a format is tried out here.
                    this.$emit('saved');
                })
                .catch((errors) => {
                    this.$notify.error(this.$errorMessage(errors));
                })
                .always(() => {
                    this.processing = false;
                });
        }
    }
}
</script>

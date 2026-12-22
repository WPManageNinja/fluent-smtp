<template>
    <!--
        One screen for the channels that are only a URL to post to. Teams is one of
        them: what differs is the message the server sends, not what is asked here.
    -->
    <div class="fss_alert_settings">
        <div v-if="!isConfigured">
            <p class="fss_alert_settings__intro">
                <template v-if="isTeams">
                    {{ $t('__TEAMS_INTRO') }} <a target="_blank" rel="noopener" href="https://support.microsoft.com/en-us/workflows/send-messages-in-teams-using-incoming-webhooks">{{ $t('How to create a Teams webhook') }}</a>.
                </template>
                <template v-else>{{ $t('__WEBHOOK_INTRO') }}</template>
            </p>
            <el-form class="fss_compact_form fss_alert_settings__form" :model="newForm" label-position="top" @submit.prevent>
                <el-form-item :label="$t('Webhook URL')">
                    <el-input v-model="newForm.webhook_url" placeholder="https://"/>
                </el-form-item>
                <el-form-item>
                    <el-button @click="registerSite()" v-loading="processing"
                               :disabled="!newForm.webhook_url || processing"
                               type="primary">
                        {{ $t('Connect') }}
                    </el-button>
                </el-form-item>
            </el-form>
            <p class="fss_alert_settings__privacy-note">{{ $t('__WEBHOOK_PRIVACY') }}</p>
        </div>
        <div v-else class="fss_alert_info">
            <p class="fss_alert_info__description">
                {{ isTeams ? $t('__TEAMS_NOTIFICATION_ENABLED') : $t('__WEBHOOK_NOTIFICATION_ENABLED') }}
            </p>
            <channel-actions :channel_key="channel_key" :channel_title="channel_config.title"/>
        </div>
    </div>
</template>

<script type="text/babel">
import ChannelActions from './_ChannelActions.vue';

export default {
    name: 'WebhookNotification',
    components: {ChannelActions},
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
    computed: {
        isTeams() {
            return this.channel_key === 'teams';
        },
        isConfigured() {
            const settings = this.notification_settings[this.channel_key];
            return settings && settings.status == 'yes' && settings.webhook_url;
        }
    },
    data() {
        return {
            processing: false,
            newForm: {
                webhook_url: ''
            },
        }
    },
    methods: {
        registerSite() {
            this.processing = true;
            this.$post(`settings/${this.channel_key}/register`, {
                settings: this.newForm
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
        }
    }
}
</script>

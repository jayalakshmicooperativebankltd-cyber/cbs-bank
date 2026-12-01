package `in`.jayalakshmi.smsrelay

import android.Manifest
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.provider.Telephony
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.workDataOf
import java.util.concurrent.TimeUnit

/** Reads ONLY permitted sender's incoming credit notifications; never reads OTPs. */
class BankSmsRelayReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Telephony.Sms.Intents.SMS_RECEIVED_ACTION) return
        if (context.checkSelfPermission(Manifest.permission.RECEIVE_SMS) != PackageManager.PERMISSION_GRANTED) return
        val settings = RelayConfig.load(context) ?: return
        if (!settings.enabled) return
        val parts = Telephony.Sms.Intents.getMessagesFromIntent(intent)
        if (parts.isEmpty()) return
        val sender = parts.first().displayOriginatingAddress.orEmpty().uppercase().trim()
        val allowed = settings.sender.uppercase()
        val senderMatches = sender == allowed || Regex("^[A-Z]{2}-" + Regex.escape(allowed) + "$").matches(sender)
        if (!senderMatches) return
        val body = parts.joinToString("") { it.displayMessageBody.orEmpty() }.take(1900)
        if (!Regex("(?i)\\b(credited|credit|received|deposited)\\b").containsMatchIn(body)) return
        if (Regex("(?i)\\b(OTP|one.time.password|debited|debit)\\b").containsMatchIn(body)) return
        if (!Regex("(?i)(UTR|RRN|UPI\\s*(REF|TXN))").containsMatchIn(body)) return

        val request = OneTimeWorkRequestBuilder<BankSmsRelayWorker>()
            .setInputData(workDataOf("sender" to sender, "message" to body))
            .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 30, TimeUnit.SECONDS)
            .build()
        WorkManager.getInstance(context).enqueue(request)
        RelayStatus.write(context, "Bank credit SMS queued (NOT credited to Savings)")
    }
}

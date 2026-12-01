// Source example: integrate into your EXISTING privately-managed Android SMS-relay app.
// Dependencies: androidx.work:work-runtime-ktx; androidx.security:security-crypto
package in.jayalakshmi.smsrelay

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.provider.Telephony
import androidx.security.crypto.EncryptedSharedPreferences
import androidx.security.crypto.MasterKey
import androidx.work.*
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL
import java.nio.charset.StandardCharsets
import java.security.SecureRandom
import java.util.concurrent.TimeUnit
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

object RelayConfig {
    private fun prefs(ctx: Context) = EncryptedSharedPreferences.create(
        ctx, "jlk_private_relay", MasterKey.Builder(ctx)
            .setKeyScheme(MasterKey.KeyScheme.AES256_GCM).build(),
        EncryptedSharedPreferences.PrefKeyEncryptionScheme.AES256_SIV,
        EncryptedSharedPreferences.PrefValueEncryptionScheme.AES256_GCM)
    // Call from the app's private owner setup screen after Super Admin registers this device.
    fun configure(ctx: Context, base: String, code: String, secret: String, sender: String) {
        require(base.startsWith("https://"))
        require(code.matches(Regex("[A-F0-9]{32}")))
        require(secret.matches(Regex("[a-f0-9]{64}")))
        require(sender.matches(Regex("[A-Z0-9-]{3,48}")))
        prefs(ctx).edit().putString("base",base.trimEnd('/'))
            .putString("code",code).putString("secret",secret)
            .putString("sender",sender).apply()
    }
    fun get(ctx: Context,key: String) = prefs(ctx).getString(key,"") ?: ""
}
class BankSmsRelayReceiver: BroadcastReceiver() {
    override fun onReceive(context: Context,intent: Intent) {
        if(intent.action != Telephony.Sms.Intents.SMS_RECEIVED_ACTION)return
        val parts=Telephony.Sms.Intents.getMessagesFromIntent(intent)
        if(parts.isEmpty())return
        val from=parts.first().displayOriginatingAddress ?: return
        val body=parts.joinToString("") {it.displayMessageBody ?: ""}.take(1900)
        val bank=RelayConfig.get(context,"sender")
        if(bank.isBlank())return
        val normalized=from.uppercase()
        if(normalized!=bank && !Regex("^[A-Z]{2}-"+Regex.escape(bank)+"$").matches(normalized))return
        if(!Regex("(?i)\\b(credited|credit|received|deposited)\\b").containsMatchIn(body))return
        if(Regex("(?i)\\b(debited|debit|OTP|one.time.password)\\b").containsMatchIn(body))return
        if(!Regex("(?i)(UTR|RRN|UPI\\s*(REF|TXN))").containsMatchIn(body))return
        val task=OneTimeWorkRequestBuilder<BankSmsRelayWorker>()
            .setInputData(workDataOf("sender" to from,"message" to body))
            .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL,30,TimeUnit.SECONDS).build()
        WorkManager.getInstance(context).enqueue(task)
    }
}
class BankSmsRelayWorker(ctx:Context,params:WorkerParameters):Worker(ctx,params) {
    override fun doWork():Result {
        val base=RelayConfig.get(applicationContext,"base")
        val code=RelayConfig.get(applicationContext,"code")
        val secret=RelayConfig.get(applicationContext,"secret")
        if(!base.startsWith("https://")||code.isEmpty()||secret.isEmpty())return Result.failure()
        val from=inputData.getString("sender") ?: return Result.failure()
        val msg=inputData.getString("message") ?: return Result.failure()
        val raw=JSONObject().put("device_code",code).put("sender",from).put("message",msg).toString()
        val ts=(System.currentTimeMillis()/1000).toString()
        val bytes=ByteArray(24).also {SecureRandom().nextBytes(it)}
        val nonce=bytes.joinToString("") {"%02x".format(it)}
        val mac=Mac.getInstance("HmacSHA256")
        mac.init(SecretKeySpec(secret.toByteArray(StandardCharsets.UTF_8),"HmacSHA256"))
        val signature=mac.doFinal("$ts.$nonce.$raw".toByteArray(StandardCharsets.UTF_8))
            .joinToString("") {"%02x".format(it)}
        var c:HttpURLConnection?=null
        return try {
            c=(URL("$base/api/relay/savings-qr/sms").openConnection() as HttpURLConnection)
            c.requestMethod="POST"; c.connectTimeout=10000;c.readTimeout=10000;c.doOutput=true
            c.setRequestProperty("Content-Type","application/json; charset=utf-8")
            c.setRequestProperty("X-JLK-Timestamp",ts)
            c.setRequestProperty("X-JLK-Nonce",nonce)
            c.setRequestProperty("X-JLK-Signature",signature)
            c.outputStream.use {it.write(raw.toByteArray(StandardCharsets.UTF_8))}
            val status=c.responseCode
            when {status in 200..299 -> Result.success()
                status==408 || status==429 || status>=500 -> Result.retry()
                else -> Result.failure()}
        }catch(_:Exception){Result.retry()}
        finally {c?.disconnect()}
    }
}

package `in`.jayalakshmi.smsrelay

import android.content.Context
import androidx.work.Worker
import androidx.work.WorkerParameters
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL
import java.security.SecureRandom
import java.util.concurrent.TimeUnit
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

/** HMAC-authenticated HTTPS POST; server records PENDING only, never posts ledger from SMS. */
class BankSmsRelayWorker(ctx: Context, params: WorkerParameters) : Worker(ctx, params) {
    override fun doWork(): Result {
        val s = RelayConfig.load(applicationContext)
        if (s == null || !s.enabled) return Result.failure()
        val sender = inputData.getString("sender") ?: return Result.failure()
        val message = inputData.getString("message") ?: return Result.failure()
        val payload = JSONObject()
            .put("device_code", s.deviceCode)
            .put("sender", sender)
            .put("message", message).toString()
        val ts = TimeUnit.MILLISECONDS.toSeconds(System.currentTimeMillis()).toString()
        val bytes = ByteArray(24).also { SecureRandom().nextBytes(it) }
        val nonce = bytes.joinToString("") { "%02x".format(it) }
        val mac = Mac.getInstance("HmacSHA256")
        // Server uses the 64-character hex secret as HMAC key material (ASCII).
        mac.init(SecretKeySpec(s.apiSecret.toByteArray(Charsets.UTF_8), "HmacSHA256"))
        val signature = mac.doFinal("$ts.$nonce.$payload".toByteArray(Charsets.UTF_8))
            .joinToString("") { "%02x".format(it) }
        var conn: HttpURLConnection? = null
        return try {
            conn = URL("${s.baseUrl}/api/relay/savings-qr/sms").openConnection() as HttpURLConnection
            conn.requestMethod = "POST"
            conn.connectTimeout = 10000
            conn.readTimeout = 10000
            conn.doOutput = true
            conn.instanceFollowRedirects = false
            conn.setRequestProperty("Content-Type", "application/json; charset=utf-8")
            conn.setRequestProperty("X-JLK-Timestamp", ts)
            conn.setRequestProperty("X-JLK-Nonce", nonce)
            conn.setRequestProperty("X-JLK-Signature", signature)
            conn.outputStream.use { it.write(payload.toByteArray(Charsets.UTF_8)) }
            val status = conn.responseCode
            when {
                status in 200..299 -> {
                    RelayStatus.write(applicationContext, "SMS accepted by CBS (BANK VERIFICATION PENDING)")
                    Result.success()
                }
                status == 408 || status == 429 || status >= 500 -> {
                    RelayStatus.write(applicationContext, "CBS HTTP $status — retry queued")
                    Result.retry()
                }
                else -> {
                    RelayStatus.write(applicationContext, "CBS HTTP $status — check device ID, sender and API setup")
                    Result.failure()
                }
            }
        } catch (_: Exception) {
            RelayStatus.write(applicationContext, "Connection failed — retry queued; check HTTPS and network")
            Result.retry()
        } finally { conn?.disconnect() }
    }
}

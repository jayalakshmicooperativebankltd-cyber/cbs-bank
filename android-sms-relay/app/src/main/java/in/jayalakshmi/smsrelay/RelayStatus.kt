package `in`.jayalakshmi.smsrelay

import android.content.Context
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/** Only operational state, not bank SMS content, amount, UTR or credentials. */
object RelayStatus {
    private const val PREF = "jlk_sms_relay_status"
    fun write(context: Context, state: String) {
        val time = SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US).format(Date())
        context.getSharedPreferences(PREF, Context.MODE_PRIVATE)
            .edit().putString("latest", "$time — $state").apply()
    }
    fun last(context: Context) = context.getSharedPreferences(PREF, Context.MODE_PRIVATE)
        .getString("latest", "No bank SMS processed yet") ?: "No bank SMS processed yet"
}

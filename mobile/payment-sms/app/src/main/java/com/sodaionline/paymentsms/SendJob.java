package com.sodaionline.paymentsms;

import android.app.job.JobInfo;
import android.app.job.JobParameters;
import android.app.job.JobScheduler;
import android.app.job.JobService;
import android.content.ComponentName;
import android.content.Context;
import android.os.Build;

/** Sends the outbox when there is a network: at once for a new SMS, plus every 15 minutes. */
public class SendJob extends JobService {
    private static final int NOW = 1, PERIODIC = 2;

    static void schedule(Context c) {
        JobScheduler js = c.getSystemService(JobScheduler.class);
        ComponentName me = new ComponentName(c, SendJob.class);
        if (js.getPendingJob(PERIODIC) == null) {
            js.schedule(new JobInfo.Builder(PERIODIC, me).setPeriodic(15 * 60 * 1000L)
                    .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY).setPersisted(true).build());
        }
        int result = JobScheduler.RESULT_FAILURE;
        if (Build.VERSION.SDK_INT >= 31) {
            result = js.schedule(now(me).setExpedited(true).build());   // fails when over quota
        }
        if (result != JobScheduler.RESULT_SUCCESS) js.schedule(now(me).build());
    }

    private static JobInfo.Builder now(ComponentName me) {
        return new JobInfo.Builder(NOW, me).setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
                .setBackoffCriteria(30000, JobInfo.BACKOFF_POLICY_EXPONENTIAL).setPersisted(true);
    }

    @Override public boolean onStartJob(JobParameters p) {
        new Thread(() -> {
            boolean done = false;
            try {
                done = Sender.run(getApplicationContext());
            } finally {
                jobFinished(p, !done);
            }
        }).start();
        return true;
    }

    @Override public boolean onStopJob(JobParameters p) { return true; }
}

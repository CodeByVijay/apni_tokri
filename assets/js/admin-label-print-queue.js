/**
 * Sequential label print queue with duplicate-click protection.
 */
(function (global) {
    'use strict';

    /**
     * @param {object} hooks
     * @param {function} hooks.onUpdate
     * @param {function} hooks.onJobStart
     * @param {function} hooks.onJobDone
     * @param {function} hooks.onJobFail
     */
    function createQueue(hooks) {
        hooks = hooks || {};
        var jobs = [];
        var running = false;
        var cancelled = false;
        var activeIndex = -1;

        function emit() {
            if (typeof hooks.onUpdate === 'function') {
                hooks.onUpdate({
                    jobs: jobs.map(function (j) { return Object.assign({}, j); }),
                    running: running,
                    cancelled: cancelled,
                    activeIndex: activeIndex,
                    total: jobs.length,
                });
            }
        }

        function setJobs(list) {
            jobs = (list || []).map(function (raw, idx) {
                return {
                    id: raw.id || 'job-' + idx,
                    label: raw.label || null,
                    status: 'pending',
                    error: '',
                    meta: raw.meta || {},
                };
            });
            cancelled = false;
            activeIndex = -1;
            emit();
        }

        function cancelPending() {
            if (running) {
                cancelled = true;
            }
            jobs.forEach(function (j) {
                if (j.status === 'pending') {
                    j.status = 'cancelled';
                }
            });
            emit();
        }

        function canStart() {
            return jobs.length > 0 && !running;
        }

        /**
         * @param {function(number, object): Promise<void>} worker
         */
        function start(worker) {
            if (running || jobs.length === 0) {
                return Promise.resolve();
            }
            running = true;
            cancelled = false;
            emit();

            var chain = Promise.resolve();
            jobs.forEach(function (job, index) {
                if (job.status === 'cancelled') {
                    return;
                }
                chain = chain.then(function () {
                    if (cancelled) {
                        return;
                    }
                    if (job.status !== 'pending') {
                        return;
                    }
                    activeIndex = index;
                    job.status = 'printing';
                    emit();
                    if (typeof hooks.onJobStart === 'function') {
                        hooks.onJobStart(job, index, jobs.length);
                    }
                    return worker(index, job).then(function () {
                        job.status = 'submitted';
                        if (typeof hooks.onJobDone === 'function') {
                            hooks.onJobDone(job, index, jobs.length);
                        }
                    }).catch(function (err) {
                        job.status = 'failed';
                        job.error = err && err.message ? err.message : 'Failed';
                        if (typeof hooks.onJobFail === 'function') {
                            hooks.onJobFail(job, index, jobs.length, err);
                        }
                        cancelled = true;
                    }).then(function () {
                        emit();
                    });
                });
            });

            return chain.finally(function () {
                running = false;
                activeIndex = -1;
                emit();
            });
        }

        function retryJob(index) {
            var job = jobs[index];
            if (!job || job.status !== 'failed') {
                return;
            }
            job.status = 'pending';
            job.error = '';
            cancelled = false;
            emit();
        }

        /** Mark every non-cancelled job pending so the next Send builds fresh CPCL. */
        function prepareForReprint() {
            jobs.forEach(function (j) {
                if (j.status === 'cancelled') {
                    return;
                }
                j.status = 'pending';
                j.error = '';
            });
            running = false;
            cancelled = false;
            activeIndex = -1;
            emit();
        }

        function updateJobLabel(index, label) {
            if (!jobs[index]) {
                return;
            }
            jobs[index].label = label;
        }

        return {
            setJobs: setJobs,
            start: start,
            cancelPending: cancelPending,
            canStart: canStart,
            retryJob: retryJob,
            prepareForReprint: prepareForReprint,
            updateJobLabel: updateJobLabel,
            isRunning: function () { return running; },
            getJobs: function () { return jobs.slice(); },
        };
    }

    global.AtLabelQueue = { create: createQueue };
})(typeof window !== 'undefined' ? window : globalThis);